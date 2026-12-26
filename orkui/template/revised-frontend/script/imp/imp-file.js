/*
 * ImpFile: loading, decoding and saving image files in the browser, shared by
 * Image Studio (imp-studio.js) and Print Studio (imp-print-studio.js,
 * imp-print-export.js).
 *
 *   loadImage(url) -> Promise<HTMLImageElement>
 *   decodeBounded(blob, w, h) -> Promise<ImageBitmap|HTMLImageElement>
 *       The picture, no larger than MASTER_EDGE on the long side. w, h: its
 *       full size. Rejects when it won't decode (out of memory, a bad body);
 *       the caller has the words for that.
 *   blobBytes(blob) -> Promise<Uint8Array>
 *   save(blob, name)   downloads it
 */
(function (root) {
    'use strict';

    // Safety cap on a decoded master's long edge. Stored masters are already
    // capped server-side (ImpMedia::MAX_EDGE), so this only guards against a
    // future change there; the largest post export is 2560 px.
    var MASTER_EDGE = 6000;

    function loadImage(url) {
        return new Promise(function (resolve, reject) {
            var img = new Image();
            img.decoding = 'async';
            img.onload = function () { resolve(img); };
            img.onerror = function () { reject(new Error('image')); };
            img.src = url;
        });
    }

    function decodeBounded(blob, w, h) {
        if (!root.createImageBitmap) {
            var url = URL.createObjectURL(blob);
            return loadImage(url).then(function (img) { URL.revokeObjectURL(url); return img; }, function (e) {
                URL.revokeObjectURL(url);
                throw e;
            });
        }
        // Callers read the decoded width, so the paint scale always matches.
        var long = Math.max(w, h);
        var k = long > 0 ? Math.min(1, MASTER_EDGE / long) : 1;
        var opts = k < 1 ? { resizeWidth: Math.max(1, Math.round(w * k)), resizeHeight: Math.max(1, Math.round(h * k)), resizeQuality: 'high' } : undefined;
        var p;
        try { p = opts ? root.createImageBitmap(blob, opts) : root.createImageBitmap(blob); } catch (e) { p = Promise.reject(e); }
        return p.catch(function (e) {
            // A browser without the resize options: try plain once more.
            if (opts) return root.createImageBitmap(blob);
            throw e;
        });
    }

    function blobBytes(b) {
        if (b.arrayBuffer) return b.arrayBuffer().then(function (buf) { return new Uint8Array(buf); });
        return new Promise(function (resolve, reject) {
            var fr = new FileReader();
            fr.onload = function () { resolve(new Uint8Array(fr.result)); };
            fr.onerror = reject;
            fr.readAsArrayBuffer(b);
        });
    }

    function save(blob, name) {
        var url = URL.createObjectURL(blob);
        var a = document.createElement('a');
        a.href = url;
        a.download = name;
        a.rel = 'noopener';
        document.body.appendChild(a);
        a.click();
        a.remove();
        setTimeout(function () { URL.revokeObjectURL(url); }, 60000);
    }

    root.ImpFile = { loadImage: loadImage, decodeBounded: decodeBounded, blobBytes: blobBytes, save: save };
})(window);
