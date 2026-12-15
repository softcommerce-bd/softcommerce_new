/*
 * Smart QR POS: camera scanner, USB scanner and manual entry, feeding the POS cart.
 *
 *   SCAN -> the server resolves the token -> the product goes into the cart -> the cart redraws -> scan the next one.
 *
 * Everything that matters is decided on the server (what the code is, the price, the stock). This file only reads codes,
 * keeps duplicate frames from becoming duplicate scans, and draws the cart the server sends back.
 * Decoding: ZXing (BrowserQRCodeReader) on a getUserMedia stream, so it does not depend on the browser's BarcodeDetector.
 */
(function () {
  'use strict';

  var root = document.getElementById('sqp');
  if (!root) return;

  var cfg = JSON.parse(root.getAttribute('data-config'));
  var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  function $(sel) { return root.querySelector(sel); }
  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }

  var ui = {
    view: $('#sqp-view'), video: $('#sqp-video'), state: $('#sqp-state'), toasts: $('#sqp-toasts'),
    overlay: $('#sqp-overlay'), overlayMsg: $('#sqp-overlay-msg'), retry: $('#sqp-retry'),
    camera: $('#sqp-camera'), pause: $('#sqp-pause'), sound: $('#sqp-sound'),
    manual: $('#sqp-manual'), token: $('#sqp-token'), cooldown: $('#sqp-cooldown'),
    recent: $('#sqp-recent'), recentEmpty: $('#sqp-recent-empty'),
    cart: $('#sqp-cart'), lines: $('#sqp-lines'), count: $('#sqp-count'),
    subtotal: $('#sqp-subtotal'), tax: $('#sqp-tax'), discount: $('#sqp-discount'), shipping: $('#sqp-shipping'), grand: $('#sqp-grand'),
    checkout: $('#sqp-checkout'), bar: $('#sqp-bar'), barCount: $('#sqp-bar-count'), barTotal: $('#sqp-bar-total'), cartClose: $('#sqp-cart-close')
  };

  var state = {
    reader: null, controls: null, running: false, userPaused: false, starting: false,
    soundOn: true, cooldown: cfg.cooldown || 1000,
    last: { text: '', accepted: 0, seen: 0 },
    queue: Promise.resolve(), recent: [], cart: cfg.cart
  };
  try {
    var savedCd = parseInt(localStorage.getItem('sqp-cooldown'), 10);
    if (savedCd >= 500 && savedCd <= 5000) state.cooldown = savedCd;
    if (localStorage.getItem('sqp-sound') === '0') state.soundOn = false;
  } catch (e) {}
  ui.cooldown.value = String(state.cooldown);

  // ───────────────────────── server calls ─────────────────────────
  function api(url, method, body) {
    return fetch(url, {
      method: method, credentials: 'same-origin',
      headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
      body: body ? JSON.stringify(body) : undefined
    }).then(function (r) {
      if (r.status === 401 || r.status === 419) { throw { kind: 'expired' }; }
      if (r.status === 403) { throw { kind: 'forbidden' }; }
      if (r.status === 429) { throw { kind: 'tooMany' }; }
      return r.json().then(function (j) { if (!r.ok && !j.message) j.message = cfg.text.network; return j; });
    }, function () { throw { kind: 'network' }; });
  }
  function explain(err) { return (err && err.kind && cfg.text[err.kind]) || cfg.text.network; }

  // ───────────────────────── feedback ─────────────────────────
  var audio = null;
  function ensureAudio() {
    try {
      if (!audio) audio = new (window.AudioContext || window.webkitAudioContext)();
      if (audio.state === 'suspended') audio.resume();
    } catch (e) { audio = null; }
  }
  function beep(ok) {
    if (!state.soundOn) return;
    ensureAudio();
    if (!audio) return;
    try {
      var t = audio.currentTime;
      (ok ? [[1175, 0, 0.09]] : [[260, 0, 0.12], [200, 0.16, 0.16]]).forEach(function (n) {
        var o = audio.createOscillator(), g = audio.createGain();
        o.type = ok ? 'sine' : 'square'; o.frequency.value = n[0];
        g.gain.setValueAtTime(0.0001, t + n[1]);
        g.gain.exponentialRampToValueAtTime(ok ? 0.25 : 0.12, t + n[1] + 0.01);
        g.gain.exponentialRampToValueAtTime(0.0001, t + n[1] + n[2]);
        o.connect(g); g.connect(audio.destination); o.start(t + n[1]); o.stop(t + n[1] + n[2] + 0.02);
      });
    } catch (e) {}
    if (ok && navigator.vibrate) { try { navigator.vibrate(30); } catch (e) {} }
  }
  function flash(ok) {
    ui.view.classList.remove('sqp-ok', 'sqp-err');
    void ui.view.offsetWidth; // restart the animation
    ui.view.classList.add(ok ? 'sqp-ok' : 'sqp-err');
    setTimeout(function () { ui.view.classList.remove('sqp-ok', 'sqp-err'); }, 650);
  }
  function toast(kind, text, image) {
    var t = el('div', 'sqp-toast ' + kind);
    if (image) { var im = el('img'); im.src = image; im.alt = ''; im.onerror = function () { im.remove(); }; t.appendChild(im); }
    t.appendChild(el('span', '', text));
    ui.toasts.appendChild(t);
    while (ui.toasts.children.length > 3) ui.toasts.removeChild(ui.toasts.firstChild);
    setTimeout(function () { t.remove(); }, 2600);
  }
  function setState(text) { ui.state.textContent = text; }

  // ───────────────────────── scanning ─────────────────────────
  function newScanId() {
    return (window.crypto && crypto.randomUUID) ? crypto.randomUUID() : (Date.now().toString(36) + Math.random().toString(36).slice(2, 12));
  }

  /*
   * A camera sees the same label in dozens of frames. The rule:
   *  - a different code is accepted at once;
   *  - the same code is ignored until the cooldown has passed since it was last added;
   *  - after that it is added again only if the label left the view in between, or has been held there for 2.5 cooldowns
   *    (so holding a label still adds once, not once a second, while taking it away and showing it again adds one more).
   * Nothing is blocked for good: the same code can always be scanned again.
   */
  function onDetected(text) {
    var now = Date.now(), l = state.last;
    if (text === l.text) {
      var sinceAdd = now - l.accepted, sinceSeen = now - l.seen;
      l.seen = now;
      if (sinceAdd < state.cooldown) return;
      if (sinceSeen < 350 && sinceAdd < state.cooldown * 2.5) return;
    }
    state.last = { text: text, accepted: now, seen: now };
    submit(text);
  }

  function submit(text) {
    text = String(text || '').trim();
    if (!text) return;
    ensureAudio();
    var scanId = newScanId();
    // one scan at a time, in order, so the cart answers always arrive in the order the labels were read
    state.queue = state.queue.then(function () {
      setState('...');
      return api(cfg.urls.scan, 'POST', { token: text, scan_id: scanId }).then(function (res) {
        if (res.cart) { state.cart = res.cart; renderCart(); }
        if (res.duplicate) return;
        var item = res.item;
        if (res.ok) {
          beep(true); flash(true);
          var line = findLine(item);
          toast('ok', (item ? item.name : '') + (line ? '  ×' + line.qty : ''), item && item.image);
          pushRecent(item, 'ok', line ? line.qty : null);
        } else {
          beep(false); flash(false);
          toast('err', res.message || 'Not accepted', item && item.image);
          pushRecent(item, 'err', null, res.message);
        }
      }).catch(function (err) {
        beep(false); flash(false); toast('err', explain(err));
      }).then(function () { setState(state.running ? 'Scanning' : (state.userPaused ? cfg.text.paused : '')); });
    });
  }

  function findLine(item) {
    if (!item || !state.cart) return null;
    for (var i = 0; i < state.cart.items.length; i++) {
      var l = state.cart.items[i];
      if (l.product_id === item.product_id && l.variant === item.variant) return l;
    }
    return null;
  }

  function pushRecent(item, kind, qty, message) {
    state.recent.unshift({ item: item, kind: kind, qty: qty, message: message, at: new Date() });
    state.recent = state.recent.slice(0, 8);
    ui.recent.textContent = '';
    state.recent.forEach(function (r) {
      var li = el('li', 'list-group-item sqp-recent-item');
      if (r.item && r.item.image) { var im = el('img'); im.src = r.item.image; im.alt = ''; im.onerror = function () { im.style.visibility = 'hidden'; }; li.appendChild(im); }
      var body = el('div', 'flex-grow-1');
      body.appendChild(el('div', 'fw-600 fs-13', r.item ? r.item.name : (r.kind === 'ok' ? '' : 'Scan not accepted')));
      body.appendChild(el('div', 'fs-12 ' + (r.kind === 'ok' ? 'text-success' : 'text-danger'),
        r.kind === 'ok' ? ((r.item.variant ? r.item.variant + ' · ' : '') + (r.item.unit_price_text || '') + (r.qty ? ' · ×' + r.qty : '')) : (r.message || '')));
      li.appendChild(body);
      li.appendChild(el('span', 'fs-11 text-muted', r.at.toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' })));
      ui.recent.appendChild(li);
    });
  }

  // ───────────────────────── camera ─────────────────────────
  function showOverlay(msg, canRetry) {
    ui.overlayMsg.textContent = msg; ui.retry.hidden = !canRetry; ui.overlay.hidden = false; setState('');
  }
  function hideOverlay() { ui.overlay.hidden = true; }

  function stopCamera() {
    state.running = false;
    // reset() stops the camera tracks AND the decode loop (ZXing 0.21 has no controls object to stop); without it the loop would keep
    // reading the last frame and keep re-scanning it while paused
    try { if (state.controls && typeof state.controls.stop === 'function') state.controls.stop(); } catch (e) {}
    try { if (state.reader) state.reader.reset(); } catch (e) {}
    state.controls = null;
    try { var s = ui.video.srcObject; if (s) s.getTracks().forEach(function (t) { t.stop(); }); } catch (e) {}
    ui.video.srcObject = null;
  }

  function startCamera() {
    if (state.starting || state.running) return Promise.resolve();
    if (!window.isSecureContext) { showOverlay(cfg.text.insecure, false); return Promise.resolve(); }
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || !window.ZXing) { showOverlay(cfg.text.noCamera, false); return Promise.resolve(); }

    state.starting = true; hideOverlay(); setState('Starting camera...');
    var deviceId = ui.camera.value || null;
    try { if (!deviceId) deviceId = localStorage.getItem('sqp-camera') || null; } catch (e) {}

    if (!state.reader) {
      var hints = new Map();
      hints.set(ZXing.DecodeHintType.POSSIBLE_FORMATS, [ZXing.BarcodeFormat.QR_CODE]);
      hints.set(ZXing.DecodeHintType.TRY_HARDER, true);
      state.reader = new ZXing.BrowserQRCodeReader(hints, 120);
    }

    function constraintsFor(id) {
      var v = { width: { ideal: 1280 }, height: { ideal: 720 } };
      if (id) v.deviceId = { exact: id }; else v.facingMode = { ideal: 'environment' }; // rear camera on phones
      return { video: v, audio: false };
    }
    function begin(id) {
      return state.reader.decodeFromConstraints(constraintsFor(id), ui.video, function (result) {
        if (result) onDetected(result.getText());
      });
    }

    return begin(deviceId).catch(function (err) {
      // a remembered camera that is gone: fall back to the default one
      if (deviceId && err && (err.name === 'OverconstrainedError' || err.name === 'NotFoundError')) { try { localStorage.removeItem('sqp-camera'); } catch (e) {} return begin(null); }
      throw err;
    }).then(function (controls) {
      state.controls = controls; state.running = true; state.starting = false;
      setState('Scanning');
      return listCameras();
    }).catch(function (err) {
      state.starting = false; state.running = false;
      var name = err && err.name;
      if (name === 'NotAllowedError' || name === 'SecurityError' || name === 'PermissionDeniedError') showOverlay(cfg.text.denied, true);
      else if (name === 'NotReadableError' || name === 'TrackStartError') showOverlay(cfg.text.busy, true);
      else showOverlay(cfg.text.noCamera, true);
    });
  }

  function listCameras() {
    if (!navigator.mediaDevices.enumerateDevices) return;
    return navigator.mediaDevices.enumerateDevices().then(function (devices) {
      var cams = devices.filter(function (d) { return d.kind === 'videoinput'; });
      var current = '';
      try { current = ui.video.srcObject.getVideoTracks()[0].getSettings().deviceId || ''; } catch (e) {}
      ui.camera.textContent = '';
      ui.camera.appendChild(Object.assign(el('option', '', 'Default camera'), { value: '' }));
      cams.forEach(function (c, i) {
        var o = el('option', '', c.label || ('Camera ' + (i + 1))); o.value = c.deviceId; ui.camera.appendChild(o);
      });
      ui.camera.value = current;
    });
  }

  function pause() { state.userPaused = true; stopCamera(); setState(cfg.text.paused); setPauseButton(); }
  function resume() { state.userPaused = false; setPauseButton(); startCamera(); }
  function setPauseButton() {
    ui.pause.querySelector('span').textContent = state.userPaused ? 'Resume' : 'Pause';
    ui.pause.querySelector('i').className = 'las ' + (state.userPaused ? 'la-play' : 'la-pause');
  }

  ui.pause.addEventListener('click', function () { state.userPaused ? resume() : pause(); });
  ui.retry.addEventListener('click', function () { stopCamera(); startCamera(); });
  ui.camera.addEventListener('change', function () {
    try { localStorage.setItem('sqp-camera', ui.camera.value); } catch (e) {}
    stopCamera(); if (!state.userPaused) startCamera();
  });
  ui.sound.addEventListener('click', function () {
    state.soundOn = !state.soundOn; ensureAudio();
    try { localStorage.setItem('sqp-sound', state.soundOn ? '1' : '0'); } catch (e) {}
    ui.sound.setAttribute('aria-pressed', String(state.soundOn));
    ui.sound.querySelector('span').textContent = state.soundOn ? 'Sound on' : 'Sound off';
    ui.sound.querySelector('i').className = 'las ' + (state.soundOn ? 'la-volume-up' : 'la-volume-mute');
    if (state.soundOn) beep(true);
  });
  ui.cooldown.addEventListener('change', function () {
    state.cooldown = parseInt(ui.cooldown.value, 10) || 1000;
    try { localStorage.setItem('sqp-cooldown', String(state.cooldown)); } catch (e) {}
  });
  // a phone locks or the tab is hidden: let go of the camera, take it back when the page returns
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) { if (state.running) { stopCamera(); setState(''); } }
    else if (!state.userPaused) { startCamera(); }
  });
  window.addEventListener('pagehide', stopCamera);

  // ───────────────────────── manual entry and USB scanners ─────────────────────────
  ui.manual.addEventListener('submit', function (e) {
    e.preventDefault();
    var v = ui.token.value.trim();
    ui.token.value = '';
    if (v) { state.last = { text: v, accepted: Date.now(), seen: Date.now() }; submit(v); }
    ui.token.focus();
  });

  /*
   * A USB scanner is a keyboard that types the code very fast and ends with Enter. Typing anywhere on the page (outside another
   * field) is collected; when Enter arrives and the characters came fast enough, it is a scan. Slow typing is left alone.
   */
  var kb = { buf: '', last: 0, gaps: [] };
  document.addEventListener('keydown', function (e) {
    var t = e.target, tag = t && t.tagName;
    var inField = tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (t && t.isContentEditable);
    if (inField && t !== ui.token) return;
    if (t === ui.token) return; // the form handles Enter for typed or pasted codes
    var now = Date.now();
    if (e.key === 'Enter') {
      var avg = kb.gaps.length ? kb.gaps.reduce(function (a, b) { return a + b; }, 0) / kb.gaps.length : 999;
      if (kb.buf.length >= 8 && avg < 60) { e.preventDefault(); var code = kb.buf; state.last = { text: code, accepted: now, seen: now }; submit(code); }
      kb.buf = ''; kb.gaps = []; return;
    }
    if (e.ctrlKey || e.metaKey || e.altKey || e.key.length !== 1) return;
    if (now - kb.last > 120) { kb.buf = ''; kb.gaps = []; } else { kb.gaps.push(now - kb.last); }
    kb.buf += e.key; kb.last = now;
  }, true);

  // ───────────────────────── cart ─────────────────────────
  function renderCart() {
    var c = state.cart || { items: [], count: 0 };
    ui.lines.textContent = '';
    if (!c.items.length) {
      ui.lines.appendChild(el('div', 'sqp-empty', 'Scan a product to start.'));
    }
    c.items.forEach(function (l) {
      var row = el('div', 'sqp-line');
      var img = el('img'); img.src = l.image || ''; img.alt = ''; img.onerror = function () { img.style.visibility = 'hidden'; };
      row.appendChild(img);

      var mid = el('div');
      mid.appendChild(el('div', 'nm', l.name));
      mid.appendChild(el('div', 'sub', (l.variant ? l.variant + ' · ' : '') + l.sku + ' · ' + l.unit_price_text));
      var qty = el('div', 'sqp-qty');
      var minus = el('button', '', '−'); minus.type = 'button'; minus.setAttribute('aria-label', 'Less');
      var input = el('input'); input.type = 'number'; input.min = String(l.min); input.max = String(l.max); input.value = String(l.qty); input.setAttribute('inputmode', 'numeric');
      var plus = el('button', '', '+'); plus.type = 'button'; plus.setAttribute('aria-label', 'More');
      minus.addEventListener('click', function () { if (l.qty > l.min) setQty(l, l.qty - 1); else removeLine(l); });
      plus.addEventListener('click', function () { setQty(l, l.qty + 1); });
      input.addEventListener('change', function () { var v = parseInt(input.value, 10); if (v >= 1) setQty(l, v); else input.value = String(l.qty); });
      qty.appendChild(minus); qty.appendChild(input); qty.appendChild(plus);
      mid.appendChild(qty);
      row.appendChild(mid);

      var right = el('div', 'tot', l.line_total_text);
      var del = el('button', 'del'); del.type = 'button'; del.setAttribute('aria-label', 'Remove'); del.innerHTML = '<i class="las la-trash-alt"></i>';
      del.addEventListener('click', function () { removeLine(l); });
      var col = el('div'); col.appendChild(right); col.appendChild(del); col.style.textAlign = 'right';
      row.appendChild(col);
      ui.lines.appendChild(row);
    });

    ui.count.textContent = c.count || 0;
    ui.barCount.textContent = c.count || 0;
    ui.subtotal.textContent = c.subtotal_text || '';
    ui.tax.textContent = c.tax_text || '';
    ui.shipping.textContent = c.shipping_text || '';
    ui.grand.textContent = c.grand_total_text || '';
    ui.barTotal.textContent = c.grand_total_text || '';
    if (document.activeElement !== ui.discount) ui.discount.value = c.discount ? String(c.discount) : '';
    ui.checkout.disabled = !(c.items && c.items.length);
  }

  function setQty(line, qty) {
    state.queue = state.queue.then(function () {
      return api(cfg.urls.quantity, 'POST', { cart_id: line.cart_id, quantity: qty }).then(function (res) {
        if (res.cart) { state.cart = res.cart; renderCart(); }
        if (!res.ok) { beep(false); toast('err', res.message); }
      }).catch(function (err) { toast('err', explain(err)); renderCart(); });
    });
  }
  function removeLine(line) {
    state.queue = state.queue.then(function () {
      return api(cfg.urls.remove, 'POST', { cart_id: line.cart_id }).then(function (res) { if (res.cart) { state.cart = res.cart; renderCart(); } })
        .catch(function (err) { toast('err', explain(err)); });
    });
  }
  ui.discount.addEventListener('change', function () {
    var v = parseFloat(ui.discount.value); if (!(v >= 0)) v = 0;
    state.queue = state.queue.then(function () {
      return api(cfg.urls.discount, 'POST', { discount: v }).then(function (res) { if (res.cart) { state.cart = res.cart; renderCart(); } })
        .catch(function (err) { toast('err', explain(err)); });
    });
  });
  ui.checkout.addEventListener('click', function () {
    ui.checkout.disabled = true;
    state.queue.then(function () { window.location.href = cfg.urls.checkout; }); // the POS opens with this same cart
  });

  // phone: the bar opens the cart as a sheet
  function toggleCart(open) { ui.cart.classList.toggle('open', open); root.classList.toggle('cart-open', open); }
  var backdrop = $('#sqp-backdrop');
  if (backdrop) backdrop.addEventListener('click', function () { toggleCart(false); });
  ui.bar.addEventListener('click', function () { toggleCart(!ui.cart.classList.contains('open')); });
  ui.cartClose.addEventListener('click', function () { toggleCart(false); });

  // ───────────────────────── go ─────────────────────────
  renderCart();
  // the cart may have changed in another tab or in the classic POS
  api(cfg.urls.cart, 'GET').then(function (res) { if (res && res.cart) { state.cart = res.cart; renderCart(); } }).catch(function () {});
  startCamera();
  ['pointerdown', 'keydown'].forEach(function (ev) { document.addEventListener(ev, ensureAudio, { once: true, capture: true }); });
})();
