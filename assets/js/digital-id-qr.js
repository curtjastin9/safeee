/**
 * SafeTrade — Digital ID: browser-side QR detection (jsQR) and PDF page rendering (pdf.js).
 *
 * What this does:  looks for a QR code in the file picked as "Front of ID" (and the optional "Live photo"),
 *                  and writes three hidden fields that auth/register.php reads:
 *                    qr_status  found | none | error      qr_payload  decoded text (max 4096 chars)      qr_where  front | live
 * What this is NOT: verification. The decoded text is UNTRUSTED user-device input. The server decodes the stored
 *                  image itself when it can, re-checks everything (signature / official endpoint / data match) and
 *                  never marks an ID "verified" because a QR could be scanned.
 *
 * Also exposes window.SafeTradeDigitalQR.fileToCanvas(file, maxDim) which renders an image OR the first page of a
 * PDF to a canvas (used by id-face.js so the face on an ePhilID PDF can be found too).
 * Nothing here can block the form: any failure just reports status=error / none.
 */
(function () {
  'use strict';

  var enabled = false;
  var results = { front: null, live: null };
  var SCRIPT_BASE = (function () {
    var s = document.currentScript && document.currentScript.src;
    return s ? s.replace(/[^\/]*$/, '') : 'assets/js/';
  })();

  function $(id) { return document.getElementById(id); }

  /* ---------- pure pixel helpers (RGBA arrays), no canvas needed, unit-testable in Node ---------- */
  function cropRGBA(src, sw, x0, y0, w, h) {
    var out = new Uint8ClampedArray(w * h * 4);
    for (var y = 0; y < h; y++) {
      var from = ((y0 + y) * sw + x0) * 4;
      out.set(src.subarray(from, from + w * 4), y * w * 4);
    }
    return out;
  }
  function downscaleRGBA(src, sw, sh, factor) {          // box filter, factor > 1
    var w = Math.max(1, Math.floor(sw / factor)), h = Math.max(1, Math.floor(sh / factor));
    var out = new Uint8ClampedArray(w * h * 4);
    for (var y = 0; y < h; y++) {
      for (var x = 0; x < w; x++) {
        var r = 0, g = 0, b = 0, n = 0;
        var sy0 = Math.floor(y * factor), sy1 = Math.min(sh, Math.floor((y + 1) * factor));
        var sx0 = Math.floor(x * factor), sx1 = Math.min(sw, Math.floor((x + 1) * factor));
        for (var yy = sy0; yy < sy1; yy++) for (var xx = sx0; xx < sx1; xx++) {
          var i = (yy * sw + xx) * 4; r += src[i]; g += src[i + 1]; b += src[i + 2]; n++;
        }
        var o = (y * w + x) * 4; n = n || 1;
        out[o] = r / n; out[o + 1] = g / n; out[o + 2] = b / n; out[o + 3] = 255;
      }
    }
    return { data: out, width: w, height: h };
  }

  /**
   * Try hard to find a QR in one RGBA image: whole image, then smaller copies, then overlapping tiles
   * (a small QR inside a tall phone screenshot is invisible to a whole-image scan).
   * @returns {string|null} decoded text or null
   */
  function scanRGBA(data, w, h, jsQRfn) {
    var jq = jsQRfn || (typeof jsQR !== 'undefined' ? jsQR : null);
    if (!jq) throw new Error('jsQR not loaded');
    function tryOne(d, ww, hh) {
      var c = jq(d, ww, hh, { inversionAttempts: 'attemptBoth' });
      return c && c.data ? c.data : null;
    }
    var hit = tryOne(data, w, h);
    if (hit) return hit;
    var f;
    for (var k = 0; k < 3; k++) {
      f = [1.5, 2, 3][k];
      if (Math.min(w, h) / f < 120) break;
      var s = downscaleRGBA(data, w, h, f);
      hit = tryOne(s.data, s.width, s.height);
      if (hit) return hit;
    }
    // overlapping tiles at full resolution (3 columns x up to 4 rows, each ~55% of the side)
    var cols = 3, rows = h > w * 1.3 ? 4 : 3;
    var tw = Math.floor(w * 0.55), th = Math.floor(h * (rows === 4 ? 0.40 : 0.55));
    for (var r = 0; r < rows; r++) {
      for (var c = 0; c < cols; c++) {
        var x0 = cols === 1 ? 0 : Math.round(c * (w - tw) / (cols - 1));
        var y0 = rows === 1 ? 0 : Math.round(r * (h - th) / (rows - 1));
        var tile = cropRGBA(data, w, x0, y0, tw, th);
        hit = tryOne(tile, tw, th);
        if (hit) return hit;
        if (Math.min(tw, th) > 700) {                       // big tile: also try it at half size
          var half = downscaleRGBA(tile, tw, th, 2);
          hit = tryOne(half.data, half.width, half.height);
          if (hit) return hit;
        }
      }
    }
    return null;
  }

  /* ---------- file -> canvas (image or first PDF page) ---------- */
  function loadScript(src) {
    return new Promise(function (res, rej) {
      var s = document.createElement('script');
      s.src = src; s.onload = res; s.onerror = function () { rej(new Error('Could not load ' + src)); };
      document.head.appendChild(s);
    });
  }
  async function pdfToCanvas(file, maxDim) {
    if (typeof pdfjsLib === 'undefined') await loadScript(SCRIPT_BASE + 'vendor/pdf.min.js');
    pdfjsLib.GlobalWorkerOptions.workerSrc = SCRIPT_BASE + 'vendor/pdf.worker.min.js';
    var buf = await file.arrayBuffer();
    // isEvalSupported:false = hardening for pdf.js 3.x (CVE-2024-4367); the PDF only ever runs in the user's own browser.
    var doc = await pdfjsLib.getDocument({ data: buf, isEvalSupported: false, disableAutoFetch: true, disableStream: true }).promise;
    var page = await doc.getPage(1);
    var vp1 = page.getViewport({ scale: 1 });
    var scale = Math.min(4, maxDim / Math.max(vp1.width, vp1.height));
    var vp = page.getViewport({ scale: scale });
    var cv = document.createElement('canvas');
    cv.width = Math.round(vp.width); cv.height = Math.round(vp.height);
    var ctx = cv.getContext('2d');
    ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, cv.width, cv.height);
    await page.render({ canvasContext: ctx, viewport: vp }).promise;
    return cv;
  }
  function imageToCanvas(file, maxDim) {
    return new Promise(function (resolve, reject) {
      var url = URL.createObjectURL(file);
      var img = new Image();
      img.onload = function () {
        var sc = Math.min(1, maxDim / Math.max(img.naturalWidth, img.naturalHeight));
        var cv = document.createElement('canvas');
        cv.width = Math.round(img.naturalWidth * sc); cv.height = Math.round(img.naturalHeight * sc);
        cv.getContext('2d').drawImage(img, 0, 0, cv.width, cv.height);
        URL.revokeObjectURL(url);
        resolve(cv);
      };
      img.onerror = function () { URL.revokeObjectURL(url); reject(new Error('Could not read that image')); };
      img.src = url;
    });
  }
  function fileToCanvas(file, maxDim) {
    maxDim = maxDim || 1800;
    var isPdf = file.type === 'application/pdf' || /\.pdf$/i.test(file.name || '');
    return isPdf ? pdfToCanvas(file, maxDim) : imageToCanvas(file, maxDim);
  }

  async function scanFile(file) {
    var cv = await fileToCanvas(file, 2000);
    var d = cv.getContext('2d').getImageData(0, 0, cv.width, cv.height);
    var text = scanRGBA(d.data, cv.width, cv.height);
    return text === null ? { status: 'none', payload: '' } : { status: 'found', payload: String(text).slice(0, 4096) };
  }

  /* ---------- wiring ---------- */
  function publish() {
    var pick = (results.front && results.front.status === 'found') ? ['front', results.front]
             : (results.live && results.live.status === 'found') ? ['live', results.live]
             : (results.front && results.front.status === 'error') ? ['front', results.front]
             : (results.live && results.live.status === 'error') ? ['live', results.live]
             : ['front', results.front];
    var st = $('qr_status'), pl = $('qr_payload'), wh = $('qr_where'), msg = $('qr_msg');
    if (!st) return;
    var r = pick[1];
    st.value = r ? r.status : ''; pl.value = r && r.status === 'found' ? r.payload : ''; wh.value = r ? pick[0] : '';
    if (!msg) return;
    if (!r) { msg.textContent = ''; return; }
    if (r.status === 'found') { msg.textContent = '✓ A QR code was read from your ' + (pick[0] === 'live' ? 'live photo' : 'Digital ID') + '. Our server will check it — being readable does not by itself verify the ID.'; msg.style.color = '#155943'; }
    else if (r.status === 'none') { msg.textContent = 'No readable QR code found yet. Make sure the whole QR code is visible and sharp, or add the live photo below.'; msg.style.color = '#B7791F'; }
    else { msg.textContent = 'Could not scan this file for a QR code (' + (r.error || 'error') + '). You can still submit; an admin will review it.'; msg.style.color = '#B7791F'; }
  }

  function bind(inputId, slot) {
    var input = $(inputId);
    if (!input) return;
    input.addEventListener('change', function () { run(slot, input); });
  }
  function run(slot, input) {
    results[slot] = null;
    var file = input.files && input.files[0];
    if (!enabled || !file) { publish(); return Promise.resolve(); }
    if (typeof jsQR === 'undefined') { results[slot] = { status: 'error', payload: '', error: 'QR reader not loaded' }; publish(); return Promise.resolve(); }
    var msg = $('qr_msg'); if (msg) { msg.textContent = 'Looking for a QR code…'; msg.style.color = ''; }
    return scanFile(file).then(function (r) { results[slot] = r; }).catch(function (e) {
      results[slot] = { status: 'error', payload: '', error: e && e.message ? e.message : 'error' };
    }).then(publish);
  }

  function init() {
    bind('id_front', 'front');
    bind('id_live', 'live');
    var form = $('id-form');
    if (form) form.addEventListener('submit', function () { if (!enabled) { var s = $('qr_status'); if (s) { s.value = ''; $('qr_payload').value = ''; } } });
  }

  window.SafeTradeDigitalQR = {
    fileToCanvas: fileToCanvas,
    scanRGBA: scanRGBA,                       // exported for tests
    setEnabled: function (on) {
      var was = enabled; enabled = !!on;
      if (!enabled) { results = { front: null, live: null }; publish(); return; }
      if (!was) { var f = $('id_front'), l = $('id_live'); if (f && f.files && f.files[0]) run('front', f); if (l && l.files && l.files[0]) run('live', l); }
    },
  };
  if (typeof module !== 'undefined' && module.exports) module.exports = window.SafeTradeDigitalQR;
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
