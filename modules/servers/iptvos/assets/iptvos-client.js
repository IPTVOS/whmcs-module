/*
 * IPTV OS – client area behaviour: device tabs (arrow keys, Home/End),
 * copy buttons, show/hide password, and dark-page detection. No library,
 * no outside request. Texts come from data-* attributes so the template
 * keeps them in the WHMCS language file.
 */
(function () {
  'use strict';

  function isDark(el) {
    // The first ancestor with a solid background decides.
    for (var n = el; n && n.nodeType === 1; n = n.parentElement) {
      var m = getComputedStyle(n).backgroundColor.match(/rgba?\(([^)]+)\)/);
      if (!m) continue;
      var p = m[1].split(',').map(parseFloat);
      if (p.length === 4 && p[3] < 0.5) continue;
      return (0.2126 * p[0] + 0.7152 * p[1] + 0.0722 * p[2]) / 255 < 0.5;
    }
    return false;
  }

  function lum(rgb) {
    var c = rgb.map(function (v) { v /= 255; return v <= 0.03928 ? v / 12.92 : Math.pow((v + 0.055) / 1.055, 2.4); });
    return 0.2126 * c[0] + 0.7152 * c[1] + 0.0722 * c[2];
  }

  // White text on the reseller's accent must reach 4.5:1 (WCAG AA). If it
  // does not (e.g. Bootstrap 4's default #007bff, 4.0:1), darken the fill.
  function accentButton(root) {
    var probe = document.createElement('span');
    probe.style.color = 'var(--iptvos-ca-accent)';
    root.appendChild(probe);
    var m = getComputedStyle(probe).color.match(/\d+(\.\d+)?/g);
    root.removeChild(probe);
    if (!m) return;
    var rgb = m.slice(0, 3).map(Number);
    for (var i = 0; i < 12 && 1.05 / (lum(rgb) + 0.05) < 4.5; i++) {
      rgb = rgb.map(function (v) { return Math.round(v * 0.92); });
    }
    if (i > 0) root.style.setProperty('--iptvos-ca-accent-btn', 'rgb(' + rgb.join(',') + ')');
  }

  function tabs(root) {
    var list = root.querySelector('[role="tablist"]');
    if (!list) return;
    var all = Array.prototype.slice.call(list.querySelectorAll('[role="tab"]'));
    function select(tab, focus) {
      all.forEach(function (t) {
        var on = t === tab;
        t.setAttribute('aria-selected', on ? 'true' : 'false');
        t.tabIndex = on ? 0 : -1;
        root.querySelector('#' + t.getAttribute('aria-controls')).hidden = !on;
      });
      if (focus) tab.focus();
      try { localStorage.setItem('iptvos-ca-tab', tab.id); } catch (e) { /* private mode */ }
    }
    all.forEach(function (t, i) {
      t.addEventListener('click', function () { select(t, false); });
      t.addEventListener('keydown', function (e) {
        var j = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: all.length - 1 }[e.key];
        if (j === undefined) return;
        e.preventDefault();
        select(all[(j + all.length) % all.length], true);
      });
    });
    var last = null;
    try { last = document.getElementById(localStorage.getItem('iptvos-ca-tab') || ''); } catch (e) { /* ignore */ }
    if (last && all.indexOf(last) >= 0) select(last, false);
  }

  function copy(btn) {
    var input = document.getElementById(btn.getAttribute('data-copy'));
    var done = function () {
      var label = btn.querySelector('span');
      var text = label.textContent;
      label.textContent = btn.getAttribute('data-done') || 'Copied';
      btn.classList.add('is-done');
      setTimeout(function () { label.textContent = text; btn.classList.remove('is-done'); }, 1600);
    };
    var fallback = function () {
      var type = input.type; input.type = 'text'; input.select(); document.execCommand('copy'); input.type = type; done();
    };
    if (navigator.clipboard && window.isSecureContext) {
      navigator.clipboard.writeText(input.value).then(done, fallback);
    } else {
      fallback();
    }
  }

  function reveal(btn) {
    var input = document.getElementById(btn.getAttribute('data-reveal'));
    var show = input.type === 'password';
    input.type = show ? 'text' : 'password';
    btn.setAttribute('aria-pressed', show ? 'true' : 'false');
    btn.querySelector('span').textContent = btn.getAttribute(show ? 'data-hide' : 'data-show');
  }

  document.querySelectorAll('.iptvos-ca').forEach(function (root) {
    if (isDark(root)) root.classList.add('iptvos-ca--dark');
    accentButton(root);
    tabs(root);
    requestAnimationFrame(function () { root.classList.add('iptvos-ca--ready'); });
    root.addEventListener('click', function (e) {
      var b = e.target.closest('[data-copy],[data-reveal]');
      if (!b) return;
      if (b.hasAttribute('data-copy')) copy(b); else reveal(b);
    });
  });
})();
