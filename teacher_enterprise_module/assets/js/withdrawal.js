/* Withdrawal form: a unique key per request, so a double click or a
   resent form can never create two withdrawals (the server enforces it). */
(function () {
  'use strict';
  function newKey() {
    if (window.crypto && window.crypto.randomUUID) { return window.crypto.randomUUID(); }
    var a = new Uint8Array(16);
    window.crypto.getRandomValues(a);
    return Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
  }
  Array.prototype.forEach.call(document.querySelectorAll('input[name=idempotency_key][data-auto]'), function (inp) {
    if (!inp.value) { inp.value = newKey(); }
  });
  // Show what the teacher keeps after the request.
  var amount = document.getElementById('tm-withdraw-amount');
  var info = document.getElementById('tm-withdraw-left');
  if (amount && info) {
    var available = parseFloat(info.getAttribute('data-available') || '0');
    amount.addEventListener('input', function () {
      var v = parseFloat(amount.value || '0');
      info.textContent = v > 0 ? (v > available ? 'More than your available balance.' : 'Left available after this request: ₹' + (available - v).toFixed(2)) : '';
    });
  }
})();
