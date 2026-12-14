/*
 * Admin "Premium" skin: tiny, dependency-free helpers.
 *  1. light/dark switch (saved in this browser only)
 *  2. staggered entrance of cards on first paint
 *  3. count-up on dashboard numbers
 * Every step is wrapped so a failure can never break an admin page. Motion is skipped for "reduce motion".
 */
(function () {
  'use strict';
  var reduce = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function safe(fn) { try { fn(); } catch (e) { /* never break the page */ } }

  // 1. theme switch -------------------------------------------------------------------------------------------
  safe(function () {
    var root = document.documentElement;
    function set(mode) {
      root.setAttribute('data-ui-theme', mode);
      try { localStorage.setItem('ui-theme', mode); } catch (e) {}
      var b = document.querySelector('.ui-theme-toggle');
      if (b) { b.setAttribute('aria-label', mode === 'dark' ? 'Switch to light mode' : 'Switch to dark mode'); b.innerHTML = mode === 'dark' ? SUN : MOON; }
    }
    var MOON = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 12.8A9 9 0 1 1 11.2 3a7 7 0 0 0 9.8 9.8z"/></svg>';
    var SUN = '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/></svg>';
    // sit beside the language / notification buttons, vertically centred like them
    var anchor = document.querySelector('#lang-change');
    anchor = anchor ? anchor.closest('.aiz-topbar-item') : null;
    if (!anchor) { var items = document.querySelectorAll('.aiz-topbar .aiz-topbar-item'); anchor = items.length ? items[items.length - 1] : null; }
    if (!anchor || !anchor.parentNode) return;
    var wrap = document.createElement('div');
    wrap.className = 'aiz-topbar-item mr-3 d-flex align-items-center';
    var btn = document.createElement('button');
    btn.type = 'button'; btn.className = 'ui-theme-toggle';
    btn.addEventListener('click', function () { set(root.getAttribute('data-ui-theme') === 'dark' ? 'light' : 'dark'); });
    wrap.appendChild(btn);
    anchor.parentNode.insertBefore(wrap, anchor);
    set(root.getAttribute('data-ui-theme') === 'dark' ? 'dark' : 'light');
  });

  // 1b. logo fallback: a missing/broken logo image becomes the shop name as text ---------------------------------
  safe(function () {
    document.querySelectorAll('.aiz-side-nav-logo-wrap img').forEach(function (img) {
      function swap() {
        if (img.dataset.uiSwapped) return; img.dataset.uiSwapped = '1';
        var t = document.createElement('span'); t.className = 'ui-logo-text';
        t.textContent = img.getAttribute('alt') || (document.title.split('|')[0] || 'Admin').trim();
        img.replaceWith(t);
      }
      if (img.complete && img.naturalWidth === 0) swap(); else img.addEventListener('error', swap);
    });
  });


  // 1c. dark-mode safety net: a big surface that still paints near-white gets the glass look (runs on load and on switch) -----
  safe(function () {
    var root = document.documentElement;
    function sweep() {
      if (root.getAttribute('data-ui-theme') !== 'dark') return;
      var els = document.querySelectorAll('.aiz-main-content div, .aiz-main-content section, .aiz-main-content aside, .aiz-main-content table'), n = 0;
      for (var i = 0; i < els.length && n < 200; i++) {
        var e = els[i], r = e.getBoundingClientRect();
        if (r.width * r.height < 8000) continue;
        var m = getComputedStyle(e).backgroundColor.match(/[\d.]+/g);
        if (m && +m[0] > 200 && +m[1] > 200 && +m[2] > 190 && (m[3] === undefined || +m[3] > 0.85)) { e.classList.add('ui-dk-fix'); n++; }
      }
    }
    window.addEventListener('load', function () { setTimeout(sweep, 250); });
    document.addEventListener('click', function (ev) { if (ev.target.closest && ev.target.closest('.ui-theme-toggle')) setTimeout(sweep, 60); });
  });


  // 1d. a card holding an open dropdown sits above the cards after it (see .ui-raise in the CSS) ---------------------
  safe(function () {
    var raised = null;
    function lift(el) {
      var card = el && el.closest ? el.closest('.card, .dashboard-box, .dashboard-single-box, .dashboard-wide-box, .dashboard-box-full') : null;
      if (raised && raised !== card) raised.classList.remove('ui-raise');
      raised = card;
      if (card) card.classList.add('ui-raise');
    }
    document.addEventListener('show.bs.dropdown', function (e) { lift(e.target); }, true);
    document.addEventListener('shown.bs.select', function (e) { lift(e.target); }, true);
    document.addEventListener('hidden.bs.dropdown', function () { if (raised) { raised.classList.remove('ui-raise'); raised = null; } }, true);
    document.addEventListener('hidden.bs.select', function () { if (raised) { raised.classList.remove('ui-raise'); raised = null; } }, true);
    // bootstrap-select and jQuery plugins fire these through jQuery, which native listeners cannot see
    if (window.jQuery) {
      window.jQuery(document).on('show.bs.dropdown shown.bs.select', function (e) { lift(e.target); })
        .on('hidden.bs.dropdown hidden.bs.select', function () { if (raised) { raised.classList.remove('ui-raise'); raised = null; } });
    }
  });


  // 1e. file picker: mark the chosen tiles, whatever class the theme uses for "selected" ------------------------------
  // Tiles that differ from the rest are the chosen ones; the "N files selected" counter in the picker's footer says how
  // many to expect, which settles the cases where the chosen tiles are the majority.
  safe(function () {
    var queued = false, busy = false;
    function classesOf(el) {
      return el ? Array.prototype.filter.call(el.classList, function (x) { return x !== 'ui-picked'; }).sort().join(' ') : '';
    }
    // The theme may flag the chosen file on the card itself or on the boxes around it, so all of them count.
    function signature(el) {
      var wrap = el.closest('.aiz-file-box-wrap'), box = el.closest('.aiz-file-box');
      return classesOf(el) + '|' + classesOf(box) + '|' + classesOf(wrap) + '|' + (el.getAttribute('aria-selected') || '') + '|' + (el.getAttribute('data-selected') || '');
    }
    // Best source: the picker's own list of chosen file ids (AIZ.uploader.data.selected) against each tile's data-value.
    function chosenIds() {
      try {
        var sel = window.AIZ && window.AIZ.uploader && window.AIZ.uploader.data && window.AIZ.uploader.data.selected;
        return Array.isArray(sel) ? sel.map(String) : null;
      } catch (e) { return null; }
    }
    function mark() {
      queued = false;
      var tiles = document.querySelectorAll('.aiz-uploader-select');
      if (!tiles.length) return;
      busy = true;
      var picked = [], ids = chosenIds();
      var hasValue = tiles[0].hasAttribute('data-value') || (window.jQuery && window.jQuery(tiles[0]).data('value') !== undefined);
      if (ids && hasValue) {
        tiles.forEach(function (t) {
          var v = t.getAttribute('data-value');
          if (v === null && window.jQuery) v = window.jQuery(t).data('value');
          if (ids.indexOf(String(v)) !== -1) picked.push(t);
        });
      } else {
        // Fallback: tiles that differ from the rest are the chosen ones; the counter says how many to expect.
        var groups = {};
        tiles.forEach(function (t) { var k = signature(t); (groups[k] = groups[k] || []).push(t); });
        var keys = Object.keys(groups);
        var counter = document.querySelector('.aiz-uploader-selected');
        var n = counter ? parseInt((counter.textContent.match(/\d+/) || [''])[0], 10) : NaN;
        var bySize = keys.filter(function (k) { return groups[k].length === n; });
        if (n > 0 && bySize.length === 1 && !(keys.length === 1 && n !== tiles.length)) {
          picked = groups[bySize[0]];
        } else if (keys.length > 1 && n !== 0) {
          keys.sort(function (x, y) { return groups[y].length - groups[x].length; });
          keys.slice(1).forEach(function (k) { picked = picked.concat(groups[k]); });
        }
      }
      tiles.forEach(function (t) { t.classList.toggle('ui-picked', picked.indexOf(t) !== -1); });
      busy = false;
    }
    function queue() { if (!queued && !busy) { queued = true; requestAnimationFrame(mark); } }
    document.addEventListener('click', function (e) { if (e.target.closest && e.target.closest('.aiz-uploader-select, .aiz-uploader-selected-clear, [data-toggle="aizUploaderAddSelected"]')) setTimeout(queue, 30); }, true);
    new MutationObserver(function () { queue(); }).observe(document.body, { subtree: true, childList: true, attributes: true, attributeFilter: ['class', 'aria-selected', 'data-selected'] });
  });


  // 1f. support aid: Ctrl+Shift+U shows how the open file picker describes its tiles (nothing is sent anywhere) --------
  safe(function () {
    document.addEventListener('keydown', function (e) {
      if (!(e.ctrlKey && e.shiftKey && (e.key === 'U' || e.key === 'u'))) return;
      var old = document.getElementById('ui-support-panel'); if (old) { old.remove(); return; }
      var tiles = document.querySelectorAll('.aiz-uploader-select'), first = tiles[0], lines = [];
      lines.push('skin: picker-v8-diag');
      lines.push('tiles: ' + tiles.length + ' | marked by skin: ' + document.querySelectorAll('.ui-picked').length);
      try { lines.push('AIZ.uploader.data.selected: ' + JSON.stringify(window.AIZ && window.AIZ.uploader && window.AIZ.uploader.data && window.AIZ.uploader.data.selected)); } catch (x) { lines.push('AIZ data: unreadable'); }
      var c = document.querySelector('.aiz-uploader-selected'); lines.push('counter: ' + (c ? c.textContent.trim() : 'none'));
      if (first) {
        lines.push('first tile: ' + first.outerHTML.replace(/\s+/g, ' ').slice(0, 420));
        var chain = [], n = first; for (var i = 0; i < 4 && n; i++, n = n.parentElement) chain.push(n.tagName.toLowerCase() + '.' + (n.className + '').replace(/\s+/g, '.'));
        lines.push('parents: ' + chain.join(' < '));
        var odd = Array.prototype.filter.call(tiles, function (t) { return t.className !== first.className; })[0];
        if (odd) lines.push('a tile with different classes: ' + odd.className);
      } else { lines.push('no picker tiles on this page'); }
      var box = document.createElement('div'); box.id = 'ui-support-panel';
      box.style.cssText = 'position:fixed;left:12px;bottom:12px;z-index:99999;max-width:min(720px,94vw);max-height:60vh;overflow:auto;background:#111;color:#f5f1ec;font:12px/1.5 monospace;padding:12px 14px;border-radius:10px;white-space:pre-wrap;word-break:break-all;box-shadow:0 10px 30px rgba(0,0,0,.5)';
      box.textContent = lines.join('\n') + '\n\n(click here to close)';
      box.addEventListener('click', function () { box.remove(); });
      document.body.appendChild(box);
    });
  });


  // 1g. page changes feel like one flow: the menu answers at once, the page eases out, a thin line shows progress, and the
  //     menu keeps its scroll position so it does not jump when the next page opens -----------------------------------------
  safe(function () {
    var calm = !(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
    var nav = document.querySelector('.aiz-side-nav-wrap') || document.querySelector('.aiz-sidebar');
    // restore the menu's scroll before the first paint of the new page
    try {
      var saved = sessionStorage.getItem('ui-nav-scroll');
      if (nav && saved !== null) nav.scrollTop = parseInt(saved, 10) || 0;
    } catch (e) {}
    function rememberScroll() { try { if (nav) sessionStorage.setItem('ui-nav-scroll', String(nav.scrollTop)); } catch (e) {} }
    window.addEventListener('pagehide', rememberScroll);
    // coming back with the Back button must not show the half-faded page
    window.addEventListener('pageshow', function () { document.body.classList.remove('ui-leaving'); });
    if (!calm) return;
    document.addEventListener('click', function (e) {
      if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
      var a = e.target.closest && e.target.closest('a[href]');
      if (!a || a.target === '_blank' || a.hasAttribute('download') || a.hasAttribute('data-toggle') || a.hasAttribute('onclick') ||
          a.classList.contains('confirm-delete') || a.closest('.modal, .dropdown-menu, .aiz-uploader-all, .bootstrap-select')) return;
      var href = a.getAttribute('href') || '';
      if (!href || href.charAt(0) === '#' || /^(javascript|mailto|tel):/i.test(href)) return;
      var url; try { url = new URL(a.href, location.href); } catch (x) { return; }
      if (url.origin !== location.origin || (url.pathname === location.pathname && url.search === location.search)) return;
      e.preventDefault();
      rememberScroll();
      if (a.classList.contains('aiz-side-nav-link')) {
        document.querySelectorAll('.aiz-side-nav-link.active').forEach(function (n) { n.classList.remove('active'); });
        a.classList.add('ui-pending');
      }
      document.body.classList.add('ui-leaving');
      setTimeout(function () { location.href = url.href; }, 230);
    });
  });

  // 2. staggered reveal ---------------------------------------------------------------------------------------
  safe(function () {
    if (reduce) return;
    var items = document.querySelectorAll('.aiz-main-content .dashboard-box, .aiz-main-content .dashboard-stack-box, .aiz-main-content .dashboard-single-box, .aiz-main-content .dashboard-wide-box, .aiz-main-content .dashboard-box-full, .aiz-main-content .card');
    var n = 0;
    for (var i = 0; i < items.length && n < 16; i++) {
      var r = items[i].getBoundingClientRect();
      if (r.top > window.innerHeight) continue; // only what is on screen at load: no work for below-the-fold content
      items[i].style.setProperty('--ui-i', n++);
      items[i].classList.add('ui-reveal');
    }
  });

  // 2b. slow-device guard: if the first frames are slow, drop the glass blur (look stays, cost goes) -----------------
  safe(function () {
    var root = document.documentElement, saved = null;
    try { saved = localStorage.getItem('ui-lite'); } catch (e) {}
    if (saved === '1') { root.classList.add('ui-lite'); return; }
    if (saved === '0' || !window.requestAnimationFrame) return;
    var last = 0, slow = 0, frames = 0;
    function tick(ts) {
      if (last) { frames++; if (ts - last > 34) slow++; }
      last = ts;
      if (frames < 40) return requestAnimationFrame(tick);
      var lite = slow > 12;
      if (lite) root.classList.add('ui-lite');
      try { localStorage.setItem('ui-lite', lite ? '1' : '0'); } catch (e) {}
    }
    setTimeout(function () { requestAnimationFrame(tick); }, 900); // after the entrance animation, so we measure normal use
  });

  // 3. count-up -----------------------------------------------------------------------------------------------
  safe(function () {
    if (reduce) return;
    var nodes = document.querySelectorAll('.executive-price, .dashboard-box h1, .dashboard-box .fs-30, .card h3.fs-20');
    nodes.forEach(function (el) {
      if (el.children.length) return;
      var text = el.textContent.trim();
      var m = text.match(/^([^\d-]*)(-?[\d,]*\.?\d+)(.*)$/);
      if (!m) return;
      var target = parseFloat(m[2].replace(/,/g, ''));
      if (!isFinite(target) || Math.abs(target) < 2 || Math.abs(target) > 1e12) return;
      var decimals = (m[2].split('.')[1] || '').length;
      var grouped = m[2].indexOf(',') !== -1;
      var start = null, dur = 750;
      function fmt(v) {
        var s = v.toFixed(decimals);
        return grouped ? Number(s).toLocaleString('en-US', { minimumFractionDigits: decimals, maximumFractionDigits: decimals }) : s;
      }
      function step(ts) {
        if (start === null) start = ts;
        var p = Math.min((ts - start) / dur, 1);
        var eased = 1 - Math.pow(1 - p, 3);
        el.textContent = m[1] + fmt(target * eased) + m[3];
        if (p < 1) requestAnimationFrame(step); else el.textContent = text; // always end on the exact server value
      }
      requestAnimationFrame(step);
    });
  });
})();
