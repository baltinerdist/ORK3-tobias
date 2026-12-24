#!/usr/bin/env node
/*
 * Renders story.json to a 1080x1920, 30fps MP4.
 *   node tools/ork-wrapped/render.js                 full video
 *   node tools/ork-wrapped/render.js --sheet         one still per slide, for a quick look
 *   node tools/ork-wrapped/render.js --serve         live preview in a browser
 *   node tools/ork-wrapped/render.js --audio x.mp3   add a music track
 *   node tools/ork-wrapped/render.js --story x.json  use another story file
 */
const http = require('http'), fs = require('fs'), path = require('path'), os = require('os');
const { spawn, spawnSync } = require('child_process');

const FPS = 30, HERE = __dirname, ROOT = path.resolve(HERE, '../..'), OUT = path.join(HERE, 'build');
const args = process.argv.slice(2), has = f => args.includes(f);
const story = has('--story') ? path.resolve(args[args.indexOf('--story') + 1]) : path.join(HERE, 'story.json');
const audio = has('--audio') ? args[args.indexOf('--audio') + 1] : null;

// Only these are served, and only to this machine.
const STATIC = {
    '/fonts/': path.join(ROOT, 'orkui/template/revised-frontend/style/fonts'),
    '/images/': path.join(ROOT, 'assets/images'),
};
const MIME = { '.html': 'text/html', '.json': 'application/json', '.svg': 'image/svg+xml', '.woff2': 'font/woff2' };

function serve(port) {
    const server = http.createServer((req, res) => {
        const url = new URL(req.url, 'http://x').pathname;
        const prefix = Object.keys(STATIC).find(p => url.startsWith(p));
        const file = url === '/' ? path.join(HERE, 'index.html')
            : url === '/story.json' ? story
                : prefix ? path.join(STATIC[prefix], path.basename(url)) : null;
        if (!file || !fs.existsSync(file)) { res.writeHead(404); return res.end(); }
        res.writeHead(200, { 'Content-Type': MIME[path.extname(file)] || 'application/octet-stream' });
        fs.createReadStream(file).pipe(res);
    });
    return new Promise((ok, fail) => server.on('error', fail).listen(port, '127.0.0.1', () => ok(server)));
}

function ffmpeg(a) {
    const p = spawn('ffmpeg', ['-y', '-loglevel', 'error', ...a], { stdio: ['pipe', 'inherit', 'inherit'] });
    p.stdin.on('error', () => {}); // the exit code below reports the failure
    p.done = new Promise((ok, fail) => {
        p.on('error', fail);
        p.on('close', c => c ? fail(new Error('ffmpeg exited ' + c)) : ok());
    });
    return p;
}

// Gain that brings a track to -14 LUFS, the usual streaming level. A flat gain keeps its dynamics.
function gainFor(file) {
    const r = spawnSync('ffmpeg', ['-hide_banner', '-i', file, '-af', 'loudnorm=print_format=json', '-f', 'null', '-'], { encoding: 'utf8' });
    const lufs = parseFloat((/"input_i"\s*:\s*"([^"]+)"/.exec(r.stderr) || [])[1]);
    if (!Number.isFinite(lufs)) throw new Error('could not measure the loudness of ' + file);
    return (-14 - lufs).toFixed(1);
}

async function main() {
    if (has('--audio') && !(audio && fs.existsSync(audio))) throw new Error('--audio needs an existing file');
    if (has('--serve')) {
        await serve(8123);
        return console.log('Preview: http://127.0.0.1:8123/  (Ctrl+C to stop)');
    }
    let pw;
    try { pw = require('playwright'); } catch { pw = require('@playwright/test'); }
    fs.mkdirSync(OUT, { recursive: true });
    const server = await serve(0), url = `http://127.0.0.1:${server.address().port}/?render`;
    const browser = await pw.chromium.launch();
    try {
        const open = async () => {
            const page = await browser.newPage({ viewport: { width: 1080, height: 1920 } });
            page.on('pageerror', e => { console.error(e); process.exitCode = 1; });
            await page.goto(url);
            await page.waitForFunction(() => window.wrapped);
            return page;
        };
        const shot = async (page, t) => {
            await page.evaluate(s => window.wrapped.seek(s), t);
            return page.screenshot({ type: 'jpeg', quality: 93 });
        };
        const first = await open();
        const { total, starts, seconds } = await first.evaluate(() => ({ ...window.wrapped, seek: 0 }));

        if (has('--sheet')) {
            const ff = ffmpeg(['-f', 'image2pipe', '-c:v', 'mjpeg', '-i', '-', '-vf', 'scale=432:-1,tile=5x' + Math.ceil(starts.length / 5), '-frames:v', '1', path.join(OUT, 'sheet.png')]);
            for (let i = 0; i < starts.length; i++) ff.stdin.write(await shot(first, starts[i] + seconds[i] - 0.1));
            ff.stdin.end();
            await ff.done;
            return console.log(`${starts.length} slides, ${total}s: ${path.join(OUT, 'sheet.png')}`);
        }

        const frames = Math.round(total * FPS), n = Math.min(4, os.cpus().length), parts = [];
        await Promise.all(Array.from({ length: n }, async (_, k) => {
            const page = k ? await open() : first, file = path.join(OUT, `part${k}.mp4`);
            parts[k] = file;
            const ff = ffmpeg(['-f', 'image2pipe', '-framerate', String(FPS), '-c:v', 'mjpeg', '-i', '-', '-c:v', 'libx264', '-preset', 'veryfast', '-crf', '18', '-pix_fmt', 'yuv420p', file]);
            for (let f = Math.floor(frames * k / n); f < Math.floor(frames * (k + 1) / n); f++) {
                if (!ff.stdin.write(await shot(page, f / FPS))) await Promise.race([new Promise(r => ff.stdin.once('drain', r)), ff.done]);
            }
            ff.stdin.end();
            await ff.done;
        }));
        const list = path.join(OUT, 'parts.txt'), out = path.join(OUT, 'ork-wrapped.mp4');
        fs.writeFileSync(list, parts.map(p => `file '${path.basename(p)}'`).join('\n'));
        const join = ffmpeg(['-f', 'concat', '-i', list,
            ...(audio ? ['-stream_loop', '-1', '-i', audio, '-map', '0:v', '-map', '1:a', '-af', `volume=${gainFor(audio)}dB,alimiter=limit=0.84:level=false,afade=t=out:st=${total - 3}:d=3`, '-c:a', 'aac', '-b:a', '192k', '-ar', '44100', '-t', String(total)] : []),
            '-c:v', 'copy', '-movflags', '+faststart', out]);
        await join.done;
        [...parts, list].forEach(f => fs.unlinkSync(f));
        console.log(`${frames} frames, ${total}s: ${out}`);
    } finally {
        await browser.close();
        server.close();
    }
}
main().catch(e => { console.error(e.message); process.exit(1); });
