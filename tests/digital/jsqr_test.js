// Browser-side QR scan logic (assets/js/digital-id-qr.js scanRGBA + vendored jsQR) against the fixture screenshots, in Node.
// Run:  npm i pngjs jpeg-js   then   node tests/digital/jsqr_test.js
const fs = require('fs'), path = require('path');
const { PNG } = require('pngjs');
global.document = { currentScript: null, readyState: 'complete', addEventListener() {}, getElementById() { return null; } };
global.window = global;
const jsQR = require('../../assets/js/vendor/jsQR.js'); global.jsQR = jsQR;
const api = require('../../assets/js/digital-id-qr.js');
const F = path.join(__dirname, 'fixtures'), P = JSON.parse(fs.readFileSync(F + '/payloads.json'));
let ok = 0, bad = 0; const t = (n, c, x) => { if (c) { ok++; console.log('PASS ' + n); } else { bad++; console.log('FAIL ' + n + ' ' + (x || '')); } };
function scan(file) { const png = PNG.sync.read(fs.readFileSync(path.join(F, file))); const t0 = Date.now(); const r = api.scanRGBA(new Uint8ClampedArray(png.data), png.width, png.height); return [r, Date.now() - t0]; }
for (const [f, k] of [['ephilid_signed_ok.png', 'signed_ok'], ['ephilid_dark_mode.png', 'signed_ok'], ['ephilid_iphone_small_qr.png', 'signed_ok'], ['ephilid_plain_url.png', 'plain_url'], ['ephilid_signed_forged.png', 'signed_forged']]) {
  const [r, ms] = scan(f); t(`jsQR decodes ${f} (${ms} ms)`, r === P[k], String(r).slice(0, 60));
}
let [r] = scan('ephilid_no_qr.png'); t('no QR -> null', r === null);
[r] = scan('ephilid_blurry_qr.png'); t('blurred QR -> null (unreadable)', r === null);
console.log(`\nPASS: ${ok}  FAIL: ${bad}`); process.exit(bad ? 1 : 0);
