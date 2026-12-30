/* Teacher Enterprise Module: shared page behaviour (admin and teacher).
   Everything here only improves the pages; every rule is checked again on
   the server, so nothing depends on this script for privacy or money. */
(function () {
  'use strict';

  // Ask before dangerous actions (forms with data-confirm="question").
  document.addEventListener('submit', function (e) {
    var form = e.target;
    if (!(form instanceof HTMLFormElement)) { return; }
    var question = form.getAttribute('data-confirm');
    if (question && !window.confirm(question)) {
      e.preventDefault();
      return;
    }
    // One click = one request: stop double submits.
    if (form.method.toLowerCase() === 'post') {
      if (form.dataset.sent === '1') { e.preventDefault(); return; }
      form.dataset.sent = '1';
      var buttons = form.querySelectorAll('button[type=submit], button:not([type])');
      // Disable after the browser has read the form (the pressed button's value must be sent).
      window.setTimeout(function () { Array.prototype.forEach.call(buttons, function (b) { b.disabled = true; }); }, 0);
      window.setTimeout(function () {
        form.dataset.sent = '';
        Array.prototype.forEach.call(buttons, function (b) { b.disabled = false; });
      }, 8000);
    }
  }, true);

  // Phone menu.
  var menuBtn = document.querySelector('[data-toggle-sidebar]');
  var sidebar = document.getElementById('tm-sidebar');
  if (menuBtn && sidebar) {
    menuBtn.addEventListener('click', function () {
      var open = sidebar.classList.toggle('is-open');
      menuBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    document.addEventListener('keydown', function (e) {
      if (e.key === 'Escape' && sidebar.classList.contains('is-open')) {
        sidebar.classList.remove('is-open');
        menuBtn.setAttribute('aria-expanded', 'false');
        menuBtn.focus();
      }
    });
  }

  // Chart values on hover / touch.
  function showTip(bar) {
    var fig = bar.closest('.tm-chart');
    var tip = fig && fig.querySelector('.tm-chart-tip');
    if (tip) { tip.textContent = bar.getAttribute('data-tip') || ''; }
  }
  document.addEventListener('mouseover', function (e) {
    if (e.target.classList && e.target.classList.contains('tm-bar')) { showTip(e.target); }
  });
  document.addEventListener('click', function (e) {
    if (e.target.classList && e.target.classList.contains('tm-bar')) { showTip(e.target); }
  });

  // "Select all" boxes: <input type=checkbox data-select-all="ids[]">
  document.addEventListener('change', function (e) {
    var t = e.target;
    var name = t.getAttribute && t.getAttribute('data-select-all');
    if (name) {
      var form = t.form || document;
      Array.prototype.forEach.call(form.querySelectorAll('input[type=checkbox][name="' + name + '"]'), function (box) { box.checked = t.checked; });
    }
    // Filters that apply as soon as they change.
    if (t.matches && t.matches('.tm-filters select')) { t.form.submit(); }
  });

  // Show / hide parts of a form: <select data-show-when> with [data-show-for="value"] blocks.
  function syncShow(select) {
    var scope = select.closest('form') || document;
    Array.prototype.forEach.call(scope.querySelectorAll('[data-show-for]'), function (el) {
      var values = el.getAttribute('data-show-for').split(' ');
      var on = values.indexOf(select.value) !== -1;
      el.classList.toggle('tm-hidden', !on);
      Array.prototype.forEach.call(el.querySelectorAll('input, select, textarea'), function (f) { f.disabled = !on; });
    });
  }
  Array.prototype.forEach.call(document.querySelectorAll('[data-show-when]'), function (sel) {
    syncShow(sel);
    sel.addEventListener('change', function () { syncShow(sel); });
  });

  // Copy buttons: <button data-copy="text">
  document.addEventListener('click', function (e) {
    var b = e.target.closest && e.target.closest('[data-copy]');
    if (!b || !navigator.clipboard) { return; }
    navigator.clipboard.writeText(b.getAttribute('data-copy')).then(function () {
      var old = b.textContent;
      b.textContent = 'Copied';
      window.setTimeout(function () { b.textContent = old; }, 1500);
    });
  });
})();
