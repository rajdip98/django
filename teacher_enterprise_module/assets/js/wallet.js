/* Wallet pages: fill-in helpers only. Balances are computed and changed
   on the server, from the ledger; this script cannot change them. */
(function () {
  'use strict';
  Array.prototype.forEach.call(document.querySelectorAll('[data-fill-amount]'), function (btn) {
    btn.addEventListener('click', function () {
      var target = document.getElementById(btn.getAttribute('data-target'));
      if (target) { target.value = btn.getAttribute('data-fill-amount'); target.focus(); }
    });
  });
  // Show the sign of an admin adjustment while typing.
  var dir = document.querySelector('select[name=direction]');
  var amount = document.querySelector('input[name=amount][data-adjust]');
  var hint = document.getElementById('tm-adjust-hint');
  function sync() {
    if (!dir || !amount || !hint) { return; }
    var v = parseFloat(amount.value || '0');
    hint.textContent = v > 0 ? (dir.value === 'debit' ? 'Takes ₹' + v.toFixed(2) + ' from the wallet.' : 'Adds ₹' + v.toFixed(2) + ' to the wallet.') : '';
  }
  if (dir && amount) { dir.addEventListener('change', sync); amount.addEventListener('input', sync); }
})();
