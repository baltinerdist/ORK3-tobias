// Flyers with several photos: which photos a layout keeps, the credit line,
// the checks, what the PDF renders as a photo and which picture is drawn where.
const test = require('node:test');
const assert = require('node:assert/strict');
const DIR = '../../orkui/template/revised-frontend/script/imp/';
const P = require(DIR + 'imp-print-core.js');
const X = require(DIR + 'imp-print-export.js');
const Paint = require(DIR + 'imp-print-paint.js');

const measure = (t, px, role) => String(t).length * px * (role === 'title' ? 0.62 : 0.5);
const rec = (credit, required, width) => ({ Width: width || 6000, Height: (width || 6000) * 2 / 3, Credit: credit, CreditRequired: required ? 1 : 0 });
const PHOTOS = { 1: rec('Ann', true), 2: rec('Bo', false), 3: rec('ann', true), 4: rec('Cy', true) };
const doc = (layout, ids, more) => P.normalizeDoc(Object.assign({
  job: 'event_poster', product: 'letter', orient: 'portrait', layout, photos: ids.map(id => ({ id })),
  text: { title: 'Spring War' }, when: { start: '2027-06-11' }, place: { name: 'Old Mill Park' }, qr: { kind: 'none', touched: true }
}, more || {}));
const lay = (d, photos) => P.layout(d, { photos: photos || PHOTOS }, measure);
const photoItems = L => L.items.filter(i => i.kind === 'photo');
const creditOf = L => (L.credit ? L.credit.lines.join(' ') : '');

test('a design keeps each photo once and no more than its layout places', () => {
  const d = doc('photo_grid', [1, 2, 2, 3, 4, 5]);
  assert.deepEqual(d.photos.map(p => [p.id, p.slot]), [[1, 'hero'], [2, 'photo2'], [3, 'photo3'], [4, 'photo4']]);
  assert.deepEqual(P.normalizeDoc(d), d);
  assert.deepEqual(doc('poster_row', [1, 2, 3, 4]).photos.map(p => p.id), [1, 2, 3]);
  assert.deepEqual(doc('poster', [1, 2]).photos.map(p => p.id), [1]);
  // A pocket card has no layout for several.
  assert.equal(P.switchProduct(d, 'card_us').photos.length, 1);
});

test('every required credit is printed, each name once; the others only when switched on', () => {
  assert.equal(creditOf(lay(doc('photo_grid', [1, 2, 3, 4]))), 'Photos: Ann, Cy');
  assert.equal(creditOf(lay(doc('photo_grid', [1, 2, 3, 4], { credit: { show: true } }))), 'Photos: Ann, Bo, Cy');
  assert.equal(creditOf(lay(doc('photo_grid', [1, 3]))), 'Photo: Ann');
  assert.equal(creditOf(lay(doc('photo_grid', [2]))), '');
});

test('when only the credits that are needed fit, those still print', () => {
  const photos = { 1: rec('Ann', true), 2: rec('B'.repeat(30000), false) };
  const L = lay(doc('photo_grid', [1, 2], { credit: { show: true } }), photos);
  assert.equal(creditOf(L), 'Photo: Ann');
  assert.equal(L.creditBlocked, false);
  assert.ok(L.dropped.includes('credit'));
});

test('an empty place blocks the download until it is filled', () => {
  const find = ids => { const d = doc('photo_strip', ids); return P.preflight(d, lay(d), { photos: PHOTOS }).filter(f => f.code === 'photo_missing'); };
  assert.equal(find([])[0].level, 'block');
  assert.match(find([1])[0].message, /one more photo/);
  assert.equal(find([1])[0].target, 'photo');
  assert.deepEqual(find([1, 2]), []);
});

test('sharpness is checked for every photo, and the message says which', () => {
  const photos = { 1: rec('', false), 2: rec('', false, 300), 3: rec('', false) };
  const d = doc('photo_grid', [1, 2, 3]);
  const small = P.preflight(d, lay(d, photos), { photos }).filter(f => /^photo_/.test(f.code));
  assert.equal(small.length, 1);
  assert.match(small[0].message, /^Photo 2 is too small/);
});

test('a photo taken down leaves the others; the last one going leaves a flyer that prints', () => {
  const d = doc('photo_grid', [1, 2, 3], { style: { layoutTouched: true } });
  const r = P.reconcile(d, { 1: PHOTOS[1], 3: PHOTOS[3] });
  assert.deepEqual([r.dropped, r.doc.layout, r.doc.photos.map(p => p.slot)], [[2], 'photo_grid', ['hero', 'photo2']]);
  assert.equal(P.reconcile(d, {}).doc.layout, 'poster');
});

test('the PDF renders both photo rows as JPEG and the words between them losslessly', () => {
  for (const orient of ['portrait', 'landscape']) {
    const L = lay(doc('photo_ends', [1, 2, 3, 4], { orient }));
    const vp = P.viewport(P.pageGeom('letter', orient), 'shop');
    const rs = P.regions(L, vp);
    assert.deepEqual(rs.map(r => r.kind), ['jpeg', 'flat', 'jpeg']);
    assert.equal(rs.reduce((a, r) => a + r.w * r.h, 0), vp.pxW * vp.pxH);
    const T = { w: vp.w, h: vp.h };
    for (const t of L.items.filter(i => i.kind === 'text')) {
      const x = t.box.x - vp.x, y = t.box.y - vp.y, f = rs[1], k = vp.pxW / T.w;
      assert.ok(x * k >= f.x - 1 && (x + t.box.w) * k <= f.x + f.w + 1 && y * k >= f.y - 1 && (y + t.box.h) * k <= f.y + f.h + 1, t.role + ' is in the lossless part');
    }
  }
});

test('the PDF details name every credit', () => {
  const d = doc('photo_grid', [1, 2, 4]);
  const info = X.pdfInfo({ doc: d, L: lay(d), photos: PHOTOS });
  assert.equal(info.Keywords, 'Photo: Ann; Photo: Cy');
  assert.ok(info.Subject.startsWith('Photos: Ann, Cy · '));
  assert.equal(info.Subject.split('Photos:').length, 2, 'said once');
});

test('each picture is drawn in its own place; one still loading leaves the others alone', () => {
  const d = doc('photo_grid', [1, 2, 3]);
  const L = lay(d);
  const drawn = [];
  const noop = () => {};
  const ctx = new Proxy({ canvas: { width: 3000, height: 4000 }, drawImage: (...a) => drawn.push(a), measureText: t => ({ width: t.length * 10 }), createLinearGradient: () => ({ addColorStop: noop }) },
    { get: (o, k) => (k in o ? o[k] : noop), set: () => true });
  const img = n => ({ n, width: 600, height: 400 });
  Paint.paint(ctx, L, { photo: [img(1), null, img(3)], photos: d.photos }, { scale: 1 });
  const items = photoItems(L);
  assert.deepEqual(drawn.map(a => [a[0].n, a[5], a[6]]), [[1, items[0].x, items[0].y], [3, items[2].x, items[2].y]]);
});

test('a title is never broken inside a word that would fit smaller', () => {
  const L = lay(doc('photo_grid', [1, 2], { orient: 'landscape', text: { title: 'Midsummer Tournaments' }, qr: { kind: 'none', touched: true } }));
  const t = L.items.find(i => i.role === 'title');
  assert.ok(t.lines.every(l => l.split(' ').every(w => ['Midsummer', 'Tournaments'].includes(w))), t.lines.join('|'));
});
