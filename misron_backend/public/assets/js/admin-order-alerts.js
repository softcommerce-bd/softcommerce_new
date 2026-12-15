/* Live new-order alerts for the admin panel: sound, toast, bell refresh, desktop/phone notification and Web Push subscription. */
(function () {
    var cfg = window.ORDER_ALERTS; if (!cfg) return;
    var LS = { get: function (k) { try { return localStorage.getItem(k); } catch (e) { return null; } }, set: function (k, v) { try { localStorage.setItem(k, v); } catch (e) {} } };
    var ctx = null, timer = null, busy = false;

    // ---- sound: a short two-tone chime made with WebAudio (needs one tap on the page first on phones) ----
    function audio() { if (!ctx) { var C = window.AudioContext || window.webkitAudioContext; if (C) ctx = new C(); } return ctx; }
    function unlock() { var c = audio(); if (c && c.state === 'suspended') c.resume(); }
    ['click', 'keydown', 'touchstart'].forEach(function (ev) { document.addEventListener(ev, unlock, { passive: true }); });
    function chime() {
        if (LS.get('oa_sound') === '0') return;
        var c = audio(); if (!c) return; if (c.state === 'suspended') c.resume();
        [[880, 0], [1175, .18], [880, .5], [1175, .68]].forEach(function (n) {
            var o = c.createOscillator(), g = c.createGain(), t = c.currentTime + n[1];
            o.type = 'sine'; o.frequency.value = n[0]; g.gain.setValueAtTime(0.0001, t); g.gain.exponentialRampToValueAtTime(0.4, t + .02); g.gain.exponentialRampToValueAtTime(0.0001, t + .32);
            o.connect(g); g.connect(c.destination); o.start(t); o.stop(t + .34);
        });
        if (navigator.vibrate) navigator.vibrate([200, 100, 200]);
    }

    // ---- toast ----
    function toast(item) {
        var el = document.createElement('a'); el.href = item.url; el.className = 'oa-toast';
        el.innerHTML = '<b>' + cfg.t.newOrder + '</b><span>' + (item.code ? '#' + String(item.code).replace(/[<>&"]/g, '') : '') + '</span>';
        document.body.appendChild(el); setTimeout(function () { el.classList.add('show'); }, 20);
        setTimeout(function () { el.classList.remove('show'); setTimeout(function () { el.remove(); }, 400); }, 9000);
    }
    var css = document.createElement('style');
    css.textContent = '.oa-toast{position:fixed;right:16px;top:70px;z-index:99999;display:flex;flex-direction:column;gap:2px;padding:12px 16px;border-radius:14px;background:#1b1713;color:#fff;text-decoration:none;box-shadow:0 14px 34px -10px rgba(0,0,0,.5);border-left:4px solid #fa7319;transform:translateX(130%);transition:transform .35s ease;max-width:calc(100vw - 32px)}.oa-toast.show{transform:none}.oa-toast:hover{color:#fff}.oa-pill{position:fixed;left:16px;bottom:calc(16px + env(safe-area-inset-bottom,0px));z-index:99998;border:0;border-radius:999px;padding:9px 15px;font:600 13px/1 Arial,sans-serif;color:#fff;background:linear-gradient(135deg,#ff9a3c,#fa7319);box-shadow:0 10px 24px -8px rgba(250,115,25,.8);cursor:pointer}.oa-pill.quiet{background:#1b1713;box-shadow:0 8px 20px -10px rgba(0,0,0,.6);opacity:.85}';
    css.textContent += '@media (max-width:575px){.oa-toast{left:12px;right:12px;top:64px;max-width:none}'
        // the bell menu is wider than a small phone: pin it to the screen edges and let its list scroll inside
        + '.aiz-topbar-item .dropdown-menu.dropdown-menu-xl{position:fixed!important;left:8px!important;right:8px!important;top:58px!important;width:auto!important;min-width:0!important;max-width:none!important;transform:none!important;margin:0!important}'
        + '.aiz-topbar-item .dropdown-menu-xl .notifications .tab-content{max-height:62vh!important;height:auto!important}'
        + '.aiz-topbar-item .dropdown-menu-xl .nav-tabs .nav-link{padding:.6rem .4rem;font-size:13px}}';
    document.head.appendChild(css);
    if (document.getElementById('sqp-bar')) { var lift = document.createElement('style'); lift.textContent = '.oa-pill{bottom:calc(84px + env(safe-area-inset-bottom,0px))!important}'; document.head.appendChild(lift); }

    // ---- bell ----
    function bell(d) {
        var badge = document.querySelector('.js-order-badge');
        if (badge) badge.style.display = d.unread > 0 ? '' : 'none';
        var tab = document.getElementById('orders-notifications');
        if (tab && d.html) tab.innerHTML = d.html;
        document.title = (d.unread > 0 ? '(' + d.unread + ') ' : '') + document.title.replace(/^\(\d+\)\s*/, '');
    }

    function desktop(item) {
        if (!('Notification' in window) || Notification.permission !== 'granted' || !document.hidden) return;
        try { var n = new Notification(cfg.t.newOrder + ' #' + item.code, { tag: 'order-' + item.id, requireInteraction: true }); n.onclick = function () { window.focus(); location.href = item.url; }; } catch (e) {}
    }

    // ---- polling ----
    function poll() {
        if (busy) return; busy = true;
        var since = parseInt(LS.get('oa_since') || '0', 10);
        fetch(cfg.urls.poll + '?since=' + since, { credentials: 'same-origin', headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
            .then(function (r) { if (!r.ok) throw new Error(r.status); return r.json(); })
            .then(function (d) {
                var seen = []; try { seen = JSON.parse(LS.get('oa_seen') || '[]'); } catch (e) {}
                var fresh = since ? d.fresh.filter(function (n) { return seen.indexOf(n.id) === -1; }) : []; // first run only sets the baseline
                if (fresh.length) {
                    chime(); fresh.slice(0, 3).forEach(function (n) { toast(n); desktop(n); });
                    seen = seen.concat(fresh.map(function (n) { return n.id; })).slice(-60); LS.set('oa_seen', JSON.stringify(seen));
                }
                LS.set('oa_since', String(d.now)); bell(d);
            })
            .catch(function () {})
            .then(function () { busy = false; });
    }
    function schedule() { clearInterval(timer); timer = setInterval(poll, document.hidden ? 60000 : cfg.interval * 1000); }
    document.addEventListener('visibilitychange', function () { schedule(); if (!document.hidden) poll(); });
    poll(); schedule();

    // ---- phone / desktop push (works with the page closed) ----
    function b64ToBytes(s) { s = (s + '='.repeat((4 - s.length % 4) % 4)).replace(/-/g, '+').replace(/_/g, '/'); var r = atob(s), a = new Uint8Array(r.length); for (var i = 0; i < r.length; i++) a[i] = r.charCodeAt(i); return a; }
    function post(url, body) { return fetch(url, { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': cfg.csrf }, body: JSON.stringify(body) }); }
    function subscribe() {
        if (!('serviceWorker' in navigator) || !('PushManager' in window)) return Promise.reject(new Error('unsupported'));
        return navigator.serviceWorker.register(cfg.sw).then(function () { return navigator.serviceWorker.ready; }).then(function (reg) {
            return reg.pushManager.getSubscription().then(function (sub) {
                if (sub) return sub;
                return fetch(cfg.urls.key, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } }).then(function (r) { return r.json(); })
                    .then(function (k) { return reg.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey: b64ToBytes(k.key) }); });
            });
        }).then(function (sub) { return post(cfg.urls.subscribe, { endpoint: sub.endpoint }); });
    }

    var pill = document.createElement('button'); pill.type = 'button'; pill.className = 'oa-pill'; pill.hidden = true; document.body.appendChild(pill);
    function paintPill() {
        var perm = ('Notification' in window) ? Notification.permission : 'unsupported';
        if (perm === 'denied') { pill.hidden = true; return; }
        pill.hidden = false;
        if (perm === 'granted') { var on = LS.get('oa_sound') !== '0'; pill.className = 'oa-pill quiet'; pill.textContent = on ? cfg.t.soundOn : cfg.t.soundOff; pill.dataset.mode = 'sound'; }
        else { pill.className = 'oa-pill'; pill.textContent = cfg.t.enable; pill.dataset.mode = 'enable'; }
    }
    pill.addEventListener('click', function () {
        unlock();
        if (pill.dataset.mode === 'sound') { LS.set('oa_sound', LS.get('oa_sound') === '0' ? '1' : '0'); if (LS.get('oa_sound') !== '0') chime(); paintPill(); return; }
        chime();
        var ask = ('Notification' in window) ? Notification.requestPermission() : Promise.resolve('unsupported');
        Promise.resolve(ask).then(function (p) { paintPill(); if (p === 'granted') return subscribe(); }).catch(function () {});
    });
    paintPill();
    // already allowed earlier: make sure this browser is subscribed
    if ('Notification' in window && Notification.permission === 'granted') subscribe().catch(function () {});
})();
