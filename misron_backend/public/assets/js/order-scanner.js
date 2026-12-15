/* Orders > QR Scanner. Camera (ZXing) and hardware keyboard-wedge scanners both end in submit() -> POST order_scanner.scan. */
(function () {
  'use strict';
  var root = document.getElementById('osc');
  if (!root) return;
  var cfg = JSON.parse(root.getAttribute('data-config'));
  var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';
  function $(id) { return document.getElementById(id); }
  function el(tag, cls, text) { var e = document.createElement(tag); if (cls) e.className = cls; if (text != null) e.textContent = text; return e; }

  var ui = {
    view: $('osc-view'), video: $('osc-video'), state: $('osc-state'), overlay: $('osc-overlay'), overlayMsg: $('osc-overlay-msg'),
    retry: $('osc-retry'), camera: $('osc-camera'), pause: $('osc-pause'), sound: $('osc-sound'), suffix: $('osc-suffix'),
    manual: $('osc-manual'), code: $('osc-code'), resEmpty: $('osc-result-empty'), res: $('osc-result-body'), recent: $('osc-recent'),
    n: { pickup: $('osc-n-pickup'), 'return': $('osc-n-return'), rej: $('osc-n-rej') }
  };
  var state = { reader: null, running: false, starting: false, paused: false, sound: true, suffix: 'Enter', last: { text: '', at: 0 }, queue: Promise.resolve(), counts: { pickup: 0, 'return': 0, rej: 0 }, audio: null };
  try {
    if (localStorage.getItem('osc-sound') === '0') state.sound = false;
    var sf = localStorage.getItem('osc-suffix'); if (sf === 'Enter' || sf === 'Tab' || sf === 'none') state.suffix = sf;
  } catch (e) {}
  ui.suffix.value = state.suffix;
  setSoundButton();

  // ── feedback
  function beep(ok) {
    if (!state.sound) return;
    try {
      state.audio = state.audio || new (window.AudioContext || window.webkitAudioContext)();
      var c = state.audio, t = c.currentTime;
      (ok ? [[1175, 0, .09]] : [[260, 0, .12], [200, .16, .16]]).forEach(function (n) {
        var o = c.createOscillator(), g = c.createGain(); o.type = 'sine'; o.frequency.value = n[0];
        g.gain.setValueAtTime(.0001, t + n[1]); g.gain.exponentialRampToValueAtTime(.25, t + n[1] + .01); g.gain.exponentialRampToValueAtTime(.0001, t + n[1] + n[2]);
        o.connect(g); g.connect(c.destination); o.start(t + n[1]); o.stop(t + n[1] + n[2] + .02);
      });
    } catch (e) {}
    try { if (navigator.vibrate) navigator.vibrate(ok ? 40 : [60, 40, 60]); } catch (e) {}
  }
  function flash(ok) { ui.view.classList.add(ok ? 'ok' : 'err'); setTimeout(function () { ui.view.classList.remove('ok', 'err'); }, 700); }
  function setState(t) { ui.state.textContent = t; }

  function row(dl, k, v) { if (v == null || v === '') return; dl.appendChild(el('dt', '', k)); dl.appendChild(el('dd', '', v)); }
  function label(s) { return ({ confirmed: 'Confirm', picked_up: 'Pickup', courier_return: 'Courier Return', cancelled: 'Cancelled', delivered: 'Delivered', pending: 'Pending' })[s] || s || ''; }

  function show(res, code) {
    var ok = !!res.ok, o = res.order || null;
    ui.resEmpty.hidden = true; ui.res.hidden = false; ui.res.textContent = '';
    var box = el('div', 'osc-res ' + (ok ? 'ok' : 'err'));
    box.appendChild(el('h5', '', res.message || ''));
    var dl = el('dl');
    if (o) {
      var id = el('dd'); var a = el('a', '', '#' + o.code); a.href = o.url; a.target = '_blank'; a.rel = 'noopener'; id.appendChild(a);
      dl.appendChild(el('dt', '', 'Order')); dl.appendChild(id);
      row(dl, 'Customer', o.customer); row(dl, 'Mobile', o.phone);
    } else { row(dl, 'Scanned', code); }
    if (res.old_status) row(dl, ok ? 'Old status' : 'Status', label(res.old_status));
    if (ok && res.new_status) row(dl, 'New status', label(res.new_status));
    if (res.remaining) row(dl, 'Try again in', res.remaining);
    if (res.picked_up_at) row(dl, 'Picked up at', res.picked_up_at);
    if (res.scanned_at) row(dl, 'Time', res.scanned_at);
    box.appendChild(dl);
    ui.res.appendChild(box);
  }

  function tally(res, code) {
    var k = res.ok ? (res.result === 'courier_return' ? 'return' : 'pickup') : 'rej';
    state.counts[k]++; ui.n[k].textContent = state.counts[k];
    var li = el('li'); var l = el('span', res.ok ? 'good' : 'bad', (res.order ? '#' + res.order.code : code) + ' · ' + (res.ok ? label(res.new_status) : (res.result === 'too_early' ? 'Already scanned' : 'Rejected')));
    li.appendChild(l); li.appendChild(el('span', 'text-muted', new Date().toLocaleTimeString()));
    ui.recent.insertBefore(li, ui.recent.firstChild);
    while (ui.recent.children.length > 8) ui.recent.removeChild(ui.recent.lastChild);
  }

  // ── server
  function submit(code) {
    code = (code || '').trim();
    if (!code) return;
    state.queue = state.queue.then(function () {
      return fetch(cfg.urls.scan, {
        method: 'POST', credentials: 'same-origin',
        headers: { 'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' },
        body: JSON.stringify({ code: code })
      }).then(function (r) {
        if (r.status === 401 || r.status === 419) return { ok: false, message: cfg.text.expired };
        if (r.status === 403) return { ok: false, message: cfg.text.forbidden };
        if (r.status === 429) return { ok: false, message: cfg.text.tooMany };
        return r.json().catch(function () { return { ok: false, message: cfg.text.network }; });
      }, function () { return { ok: false, message: cfg.text.network, netErr: true }; }).then(function (res) {
        show(res, code); beep(res.ok); flash(res.ok);
        if (!res.netErr) tally(res, code);
        else state.last = { text: '', at: 0 }; // lost scan: allow an immediate retry
      });
    });
  }

  // a camera sees one label in many frames: same code is ignored while it stays in view (2.5 s gap = it left)
  function onDetected(text) {
    var now = Date.now();
    if (text === state.last.text && now - state.last.at < 2500) { state.last.at = now; return; } // still in view: keep suppressing
    state.last = { text: text, at: now };
    submit(text);
  }

  // ── camera
  function showOverlay(m, retry) { ui.overlayMsg.textContent = m; ui.retry.hidden = !retry; ui.overlay.hidden = false; setState(''); }
  function stopCamera() {
    state.running = false;
    try { if (state.reader) state.reader.reset(); } catch (e) {}
    try { var s = ui.video.srcObject; if (s) s.getTracks().forEach(function (t) { t.stop(); }); } catch (e) {}
    ui.video.srcObject = null;
  }
  function startCamera() {
    if (state.starting || state.running) return Promise.resolve();
    if (!window.isSecureContext) { showOverlay(cfg.text.insecure, false); return Promise.resolve(); }
    if (!navigator.mediaDevices || !navigator.mediaDevices.getUserMedia || !window.ZXing) { showOverlay(cfg.text.noCamera, false); return Promise.resolve(); }
    state.starting = true; ui.overlay.hidden = true; setState('Starting camera...');
    var id = ui.camera.value || null;
    try { if (!id) id = localStorage.getItem('osc-camera') || null; } catch (e) {}
    if (!state.reader) {
      var hints = new Map();
      hints.set(ZXing.DecodeHintType.POSSIBLE_FORMATS, [ZXing.BarcodeFormat.QR_CODE]);
      hints.set(ZXing.DecodeHintType.TRY_HARDER, true);
      state.reader = new ZXing.BrowserQRCodeReader(hints, 120);
    }
    function begin(did) {
      var v = { width: { ideal: 1280 }, height: { ideal: 720 } };
      if (did) v.deviceId = { exact: did }; else v.facingMode = { ideal: 'environment' }; // rear camera first
      return state.reader.decodeFromConstraints({ video: v, audio: false }, ui.video, function (r) { if (r) onDetected(r.getText()); });
    }
    return begin(id).catch(function (err) {
      if (id && err && (err.name === 'OverconstrainedError' || err.name === 'NotFoundError')) { try { localStorage.removeItem('osc-camera'); } catch (e) {} return begin(null); }
      throw err;
    }).then(function () {
      state.running = true; state.starting = false; setState('Scanning'); return listCameras();
    }).catch(function (err) {
      state.starting = false; state.running = false;
      var n = err && err.name;
      if (n === 'NotAllowedError' || n === 'SecurityError' || n === 'PermissionDeniedError') showOverlay(cfg.text.denied, true);
      else if (n === 'NotReadableError' || n === 'TrackStartError') showOverlay(cfg.text.busy, true);
      else showOverlay(cfg.text.noCamera, true);
    });
  }
  function listCameras() {
    if (!navigator.mediaDevices.enumerateDevices) return;
    return navigator.mediaDevices.enumerateDevices().then(function (ds) {
      var cur = ''; try { cur = ui.video.srcObject.getVideoTracks()[0].getSettings().deviceId || ''; } catch (e) {}
      ui.camera.textContent = ''; var d = el('option', '', 'Default camera'); d.value = ''; ui.camera.appendChild(d);
      ds.filter(function (x) { return x.kind === 'videoinput'; }).forEach(function (c, i) { var o = el('option', '', c.label || ('Camera ' + (i + 1))); o.value = c.deviceId; ui.camera.appendChild(o); });
      ui.camera.value = cur;
    });
  }
  function setPause() { ui.pause.querySelector('span').textContent = state.paused ? 'Resume' : 'Pause'; ui.pause.querySelector('i').className = 'las ' + (state.paused ? 'la-play' : 'la-pause'); }
  function setSoundButton() { ui.sound.setAttribute('aria-pressed', String(state.sound)); ui.sound.querySelector('span').textContent = state.sound ? 'Sound on' : 'Sound off'; ui.sound.querySelector('i').className = 'las ' + (state.sound ? 'la-volume-up' : 'la-volume-mute'); }

  ui.pause.addEventListener('click', function () { state.paused = !state.paused; setPause(); if (state.paused) { stopCamera(); setState(cfg.text.paused); } else startCamera(); });
  ui.retry.addEventListener('click', function () { stopCamera(); startCamera(); });
  ui.camera.addEventListener('change', function () { try { localStorage.setItem('osc-camera', ui.camera.value); } catch (e) {} stopCamera(); if (!state.paused) startCamera(); });
  ui.sound.addEventListener('click', function () { state.sound = !state.sound; try { localStorage.setItem('osc-sound', state.sound ? '1' : '0'); } catch (e) {} setSoundButton(); if (state.sound) beep(true); });
  ui.suffix.addEventListener('change', function () { state.suffix = ui.suffix.value; try { localStorage.setItem('osc-suffix', state.suffix); } catch (e) {} });
  // phone locks / tab hidden: release the camera, auto-resume when the page is back
  document.addEventListener('visibilitychange', function () { if (document.hidden) { if (state.running) { stopCamera(); setState(''); } } else if (!state.paused) startCamera(); });
  window.addEventListener('pagehide', stopCamera);

  // ── typed / pasted
  ui.manual.addEventListener('submit', function (e) { e.preventDefault(); var v = ui.code.value; ui.code.value = ''; state.last = { text: '', at: 0 }; submit(v); ui.code.focus(); });

  // ── hardware scanner (keyboard wedge): fast keystrokes ended by the configured suffix (or a short pause when none).
  // Slow, human typing and short fragments are ignored (incomplete input is never submitted).
  var kb = { buf: '', last: 0, gaps: [], timer: null };
  function flushKb() {
    var avg = kb.gaps.length ? kb.gaps.reduce(function (a, b) { return a + b; }, 0) / kb.gaps.length : 999;
    var code = kb.buf; kb.buf = ''; kb.gaps = []; clearTimeout(kb.timer);
    if (code.length >= 6 && avg < 60) { state.last = { text: '', at: 0 }; submit(code); return true; }
    return false;
  }
  document.addEventListener('keydown', function (e) {
    var t = e.target, tag = t && t.tagName;
    if (t === ui.code) return;
    if ((tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (t && t.isContentEditable))) return;
    var now = Date.now();
    var isSuffix = state.suffix !== 'none' && e.key === state.suffix;
    if (isSuffix) { if (flushKb()) e.preventDefault(); return; }
    if (e.ctrlKey || e.metaKey || e.altKey || e.key.length !== 1) return;
    if (now - kb.last > 120) { kb.buf = ''; kb.gaps = []; } else { kb.gaps.push(now - kb.last); }
    kb.buf += e.key; kb.last = now;
    if (state.suffix === 'none') { clearTimeout(kb.timer); kb.timer = setTimeout(flushKb, 90); }
  }, true);

  startCamera();
})();
