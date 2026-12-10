/* Mr Safe — floating, draggable FAQ chatbot for SafeTrade. Self-contained: one <script> tag is enough. */
(function () {
  'use strict';
  if (window.__mrSafe) return; window.__mrSafe = true;

  var script = document.currentScript || (function () { var s = document.getElementsByTagName('script'); return s[s.length - 1]; })();
  var src = (script && script.src) || '';
  var cssHref = src.replace(/mr-safe\.js(\?.*)?$/, '').replace(/js\/$/, 'css/') + 'mr-safe.css';
  var link = document.createElement('link'); link.rel = 'stylesheet'; link.href = cssHref; document.head.appendChild(link);

  var BOT = 'Mr Safe', POS_KEY = 'mrsafe.pos', B = 62, M = 8;
  var ICON_BOT = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12 3l7 3v5c0 4.5-3 8.2-7 10-4-1.8-7-5.5-7-10V6l7-3z"/><path d="M9 12l2 2 4-4"/></svg>';
  var ICON_CHAT = '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M12 2C6.5 2 2 5.9 2 10.7c0 2.6 1.3 4.9 3.4 6.5-.1 1.3-.6 2.6-1.5 3.6a.6.6 0 0 0 .6 1c2-.3 3.7-1.1 4.9-2 .8.2 1.7.3 2.6.3 5.5 0 10-3.9 10-8.7S17.500 2 12 2zm-4 9.500a1.300 1.300 0 1 1 0-2.600 1.300 1.300 0 0 1 0 2.600zm4 0a1.300 1.300 0 1 1 0-2.600 1.300 1.300 0 0 1 0 2.600zm4 0a1.300 1.300 0 1 1 0-2.600 1.300 1.300 0 0 1 0 2.600z"/></svg>';
  var ICON_X = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round"><path d="M6 6l12 12M18 6L6 18"/></svg>';
  var ICON_SEND = '<svg viewBox="0 0 24 24" fill="currentColor"><path d="M3.400 20.400l17.500-7.500a1 1 0 0 0 0-1.800L3.400 3.600a1 1 0 0 0-1.400 1.200L4 11l9 1-9 1-2 6.200a1 1 0 0 0 1.400 1.200z"/></svg>';

  /* ---------- FAQ knowledge base ---------- */
  var FAQ = [
    { k: ['hello','hi','hey','good morning','good afternoon','good evening'], a: "Hello! I'm Mr Safe, SafeTrade's FAQ helper. Ask me about registration, ID verification, safe trading, listings or your account. Tap a topic below to start." },
    { k: ['thank','thanks','salamat'], a: "You're welcome! Anything else I can help you with?" },
    { k: ['bye','goodbye'], a: "Goodbye! Trade safe. I'm here whenever you need me." },
    { k: ['what is safetrade','about safetrade','what is this','what can i do'], a: "SafeTrade is a community marketplace where every member is identity-verified, so you can buy, sell and trade with more confidence." },
    { k: ['register','sign up','signup','create account','join'], a: "To register: 1) enter your details and verify your email with the OTP, 2) complete the face check, 3) upload a valid government ID. After review you'll get access to trade.", chips: ['Which IDs are accepted?','How long does verification take?'] },
    { k: ['accepted id','which id','valid id','what id','types of id','id types','requirements'], a: "Accepted: Philippine National ID, Passport, Driver's License, UMID, Postal ID, PRC, Voter's ID and similar, plus Digital IDs (National ID app, ePhilID and government portal IDs). Your ID must be valid, not expired, and show your full name clearly." },
    { k: ['digital id','ephilid','e-philid','qr','app id','portal'], a: "Digital IDs are supported. Upload a clear screenshot or PDF that shows the QR code. We check the QR, and an admin always reviews digital IDs. If the QR can't be read you may be asked to take a live photo of your screen.", chips: ['Why was my ID rejected?'] },
    { k: ['screenshot','pdf','png','upload format','file type','file size'], a: "Physical IDs: upload a clear photo (JPG/PNG). Digital IDs: screenshots and PDFs are fine. Keep all four corners visible, avoid glare and blur, and keep files under the size limit shown on the form." },
    { k: ['reject','rejected','denied','failed','not approved','declined','blurry','blur'], a: "Common reasons: blurry or dark photo, cropped corners, expired ID, name that doesn't match your account, or a face that doesn't match your selfie. Retake the photo in good light on a flat surface and try again.", chips: ['Can I appeal?'] },
    { k: ['appeal','try again','retry','attempts','resubmit'], a: "You can resubmit with better photos. If you've used all attempts or think it was a mistake, contact support and an admin will review your case manually." },
    { k: ['how long','review time','pending','waiting','approval','approve'], a: "Most reviews finish within 1 to 2 business days. Digital IDs and flagged submissions are always checked by an admin, so they may take a little longer. You'll be notified once there's a decision." },
    { k: ['face','selfie','liveness','camera'], a: "The face check confirms you are the person on the ID. Use good lighting, look straight at the camera, remove hats and sunglasses, and allow camera access in your browser." },
    { k: ['privacy','data','personal information','secure','safe is my'], a: "Your ID images are used only for verification and are viewable only by authorised admins. We never show your ID number publicly. Never share your ID or OTP with other users." },
    { k: ['scam','fraud','safe trading','safe trade','tips','meet','meetup','payment','pay'], a: "Safe trading tips:\n• Meet in public, well-lit places\n• Inspect items before paying\n• Don't send money in advance to anyone\n• Keep chats and deals inside SafeTrade\n• Never share OTPs or passwords", chips: ['How do I report a user?'] },
    { k: ['report','abuse','suspicious','block','harass'], a: "To report a user or listing, open their profile or the listing and choose Report, then describe what happened. Admins review every report and may suspend accounts that break the rules." },
    { k: ['listing','post item','sell','create listing','add item','upload item'], a: "To post an item, log in, go to your dashboard and choose to create a listing. Add clear photos, an honest description and a fair price. Listings may be reviewed before they appear." },
    { k: ['browse','search','find item','buy'], a: "Use Browse to search and filter items by category, price and location. Open a listing to see the seller's details and contact them." },
    { k: ['password','forgot','reset','cant login',"can't login",'login','log in','locked'], a: "Use 'Forgot password' on the login page to get a reset link by email. If your account is locked or you can't receive the email, contact support." },
    { k: ['otp','code','verification code','email not','didnt receive',"didn't receive"], a: "Check your spam folder and make sure the email is correct. You can request a new OTP after the timer ends. Codes expire quickly, so use the latest one." },
    { k: ['delete','close account','deactivate'], a: "To close your account, contact support from the email you registered with. We'll confirm your identity first." },
    { k: ['contact','support','help','admin','human','email'], a: "Need a person? Contact the SafeTrade admin team through the support/contact details on the site, or message an admin from your dashboard. Include your registered email and a short description of the problem." },
    { k: ['mr safe','who are you','your name','bot'], a: "I'm Mr Safe, SafeTrade's FAQ chatbot. I answer common questions from a built-in FAQ. For account-specific problems, please contact an admin." }
  ];
  var FALLBACK = "Sorry, I don't have an answer for that yet. Try rephrasing, pick one of the topics below, or contact an admin for account-specific help.";
  var START_CHIPS = ['How do I register?','Which IDs are accepted?','Digital ID / ePhilID','Why was my ID rejected?','Safe trading tips','Contact support'];

  function norm(s) { return ' ' + s.toLowerCase().replace(/[^a-z0-9' ]+/g, ' ').replace(/\s+/g, ' ').trim() + ' '; }
  function answer(q) {
    var t = norm(q), best = null, score = 0;
    FAQ.forEach(function (f) {
      var s = 0;
      f.k.forEach(function (w) { var n = norm(w); if (t.indexOf(n) !== -1) s += w.length + (w.indexOf(' ') > -1 ? 4 : 0); else if (w.length > 4 && t.indexOf(norm(w).trim().slice(0, -1)) !== -1) s += 1; });
      if (s > score) { score = s; best = f; }
    });
    return best ? best : { a: FALLBACK, chips: START_CHIPS.slice(0, 4) };
  }

  /* ---------- DOM ---------- */
  function el(tag, cls, html) { var e = document.createElement(tag); if (cls) e.className = cls; if (html != null) e.innerHTML = html; return e; }
  var root = el('div', 'ms-root');
  var bubble = el('button', 'ms-bubble', ICON_CHAT); bubble.type = 'button'; bubble.setAttribute('aria-label', 'Chat with Mr Safe');
  var badge = el('span', 'ms-badge', '1'); bubble.appendChild(badge);
  var greet = el('div', 'ms-greet', '👋 Hi! I\'m <b>Mr Safe</b>. Got a question?'); var gx = el('button', '', '×'); gx.type = 'button'; gx.setAttribute('aria-label', 'Dismiss'); greet.appendChild(gx);
  var win = el('div', 'ms-win'); win.setAttribute('role', 'dialog'); win.setAttribute('aria-label', 'Mr Safe FAQ chatbot');
  var head = el('div', 'ms-head', '<div class="ms-avatar">' + ICON_BOT + '<i></i></div><div class="ms-title"><b>' + BOT + '</b><span>FAQ Chatbot · Online</span></div>');
  var closeBtn = el('button', 'ms-x', ICON_X); closeBtn.type = 'button'; closeBtn.setAttribute('aria-label', 'Close chat'); head.appendChild(closeBtn);
  var msgs = el('div', 'ms-msgs'); msgs.setAttribute('aria-live', 'polite');
  var form = el('form', 'ms-form'); form.autocomplete = 'off';
  var input = el('input', 'ms-in'); input.type = 'text'; input.placeholder = 'Type your question…'; input.maxLength = 300; input.setAttribute('aria-label', 'Message');
  var send = el('button', 'ms-send', ICON_SEND); send.type = 'submit'; send.setAttribute('aria-label', 'Send');
  form.appendChild(input); form.appendChild(send);
  var foot = el('div', 'ms-foot', 'Mr Safe answers common FAQs. For account issues, contact an admin.');
  win.appendChild(head); win.appendChild(msgs); win.appendChild(form); win.appendChild(foot);
  root.appendChild(win); root.appendChild(greet); root.appendChild(bubble);

  /* ---------- chat ---------- */
  var opened = false, started = false, busy = false;
  function scroll() { msgs.scrollTop = msgs.scrollHeight; }
  function clearChips() { var c = msgs.querySelectorAll('.ms-chips'); for (var i = 0; i < c.length; i++) c[i].remove(); }
  function addMsg(text, who) {
    var row = el('div', 'ms-row ' + who);
    if (who === 'bot') row.appendChild(el('div', 'ms-mini', ICON_BOT));
    var b = el('div', 'ms-b'); b.textContent = text; row.appendChild(b);
    msgs.appendChild(row); scroll(); return row;
  }
  function addChips(list) {
    if (!list || !list.length) return;
    var w = el('div', 'ms-chips');
    list.forEach(function (t) { var c = el('button', 'ms-chip'); c.type = 'button'; c.textContent = t; c.onclick = function () { ask(t); }; w.appendChild(c); });
    msgs.appendChild(w); scroll();
  }
  function ask(q) {
    q = (q || '').trim(); if (!q || busy) return;
    clearChips(); addMsg(q, 'me'); input.value = ''; busy = true;
    var typing = el('div', 'ms-row bot ms-typing'); typing.appendChild(el('div', 'ms-mini', ICON_BOT)); typing.appendChild(el('div', 'ms-b', '<i></i><i></i><i></i>'));
    msgs.appendChild(typing); scroll();
    var r = answer(q);
    setTimeout(function () { typing.remove(); addMsg(r.a, 'bot'); addChips(r.chips || START_CHIPS.slice(0, 4)); busy = false; input.focus(); }, 550 + Math.min(r.a.length * 4, 700));
  }
  function startChat() {
    if (started) return; started = true;
    addMsg("Hi, I'm Mr Safe 👋 SafeTrade's FAQ chatbot. What would you like to know?", 'bot'); addChips(START_CHIPS);
  }
  form.addEventListener('submit', function (e) { e.preventDefault(); ask(input.value); });

  /* ---------- position & drag ---------- */
  var pos = { x: 0, y: 0 };
  function clamp() { pos.x = Math.max(M, Math.min(innerWidth - B - M, pos.x)); pos.y = Math.max(M, Math.min(innerHeight - B - M, pos.y)); }
  function save() { try { localStorage.setItem(POS_KEY, JSON.stringify({ x: pos.x / innerWidth, y: pos.y / innerHeight })); } catch (e) {} }
  function load() {
    try { var p = JSON.parse(localStorage.getItem(POS_KEY)); if (p && isFinite(p.x) && isFinite(p.y)) { pos.x = p.x * innerWidth; pos.y = p.y * innerHeight; return; } } catch (e) {}
    pos.x = innerWidth - B - 20; pos.y = innerHeight - B - 20;
  }
  function layout() {
    clamp();
    bubble.style.left = pos.x + 'px'; bubble.style.top = pos.y + 'px';
    var ww = Math.min(370, innerWidth - 16), wh = Math.min(560, innerHeight - 16);
    var cx = pos.x + B / 2, cy = pos.y + B / 2;
    var wx = cx > innerWidth / 2 ? pos.x + B - ww : pos.x; wx = Math.max(8, Math.min(innerWidth - ww - 8, wx));
    var below = cy < innerHeight / 2, wy = below ? pos.y + B + 10 : pos.y - wh - 10;
    if (below && wy + wh > innerHeight - 8) wy = Math.max(8, innerHeight - wh - 8);
    if (!below && wy < 8) wy = 8;
    win.style.left = wx + 'px'; win.style.top = wy + 'px'; win.style.transformOrigin = (cx > innerWidth / 2 ? 'right ' : 'left ') + (below ? 'top' : 'bottom');
    var gw = 210, gx0 = cx > innerWidth / 2 ? pos.x + B - gw : pos.x; gx0 = Math.max(8, Math.min(innerWidth - gw - 8, gx0));
    greet.style.left = gx0 + 'px'; greet.style.top = (below ? pos.y + B + 10 : pos.y - 62) + 'px';
  }
  function setOpen(v) {
    opened = v; root.classList.toggle('ms-open', v);
    bubble.setAttribute('aria-expanded', v ? 'true' : 'false'); greet.style.display = 'none'; badge.style.display = 'none';
    if (v) { startChat(); layout(); setTimeout(function () { input.focus(); scroll(); }, 60); }
  }
  function makeDraggable(handle, moveBubble, onTap) {
    var sx, sy, ox, oy, moved, down = false, id;
    handle.addEventListener('pointerdown', function (e) {
      if (e.button != null && e.button !== 0) return; if (e.target.closest && e.target.closest('.ms-x')) return;
      down = true; moved = false; sx = e.clientX; sy = e.clientY; ox = pos.x; oy = pos.y; id = e.pointerId;
      try { handle.setPointerCapture(id); } catch (x) {}
    });
    handle.addEventListener('pointermove', function (e) {
      if (!down) return; var dx = e.clientX - sx, dy = e.clientY - sy;
      if (!moved && Math.abs(dx) + Math.abs(dy) < 5) return;
      moved = true; bubble.classList.add('ms-drag'); pos.x = ox + dx; pos.y = oy + dy; layout(); e.preventDefault();
    });
    function up() { if (!down) return; down = false; bubble.classList.remove('ms-drag'); if (moved) save(); else if (onTap) onTap(); try { handle.releasePointerCapture(id); } catch (x) {} }
    handle.addEventListener('pointerup', up); handle.addEventListener('pointercancel', up);
  }
  makeDraggable(bubble, true, function () { setOpen(!opened); });
  makeDraggable(head, true, null);
  closeBtn.addEventListener('click', function () { setOpen(false); bubble.focus(); });
  greet.addEventListener('click', function (e) { if (e.target === gx) { greet.style.display = 'none'; } else setOpen(true); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && opened) setOpen(false); });
  addEventListener('resize', layout);

  function mount() {
    document.body.appendChild(root); load(); layout();
    setTimeout(function () { if (!opened) greet.style.display = 'block'; }, 1800);
    greet.style.display = 'none';
  }
  if (document.body) mount(); else document.addEventListener('DOMContentLoaded', mount);
})();
