/* Teacher space: small helpers. Privacy rules live on the server. */
(function () {
  'use strict';
  // Remember which tab of a page was open (only the tab name, nothing private).
  var tabs = document.querySelectorAll('.tm-tabs a');
  Array.prototype.forEach.call(tabs, function (a) {
    a.addEventListener('click', function () {
      try { window.sessionStorage.setItem('tm-tab-' + location.pathname, a.getAttribute('href')); } catch (err) { /* storage off */ }
    });
  });
  // Character counter for text areas with maxlength.
  Array.prototype.forEach.call(document.querySelectorAll('textarea[maxlength]'), function (ta) {
    var counter = document.createElement('span');
    counter.className = 'tm-muted tm-small';
    ta.insertAdjacentElement('afterend', counter);
    function update() { counter.textContent = ta.value.length + ' / ' + ta.getAttribute('maxlength'); }
    ta.addEventListener('input', update);
    update();
  });
})();
