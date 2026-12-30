/* Student exam page: countdown and the Razorpay checkout button.
   The exam opens only after the server has verified the payment. */
(function () {
  'use strict';
  var timer = document.getElementById('tm-timer');
  if (timer) {
    var end = Date.parse(timer.getAttribute('data-end'));
    var form = document.getElementById('tm-exam-form');
    var tick = function () {
      var left = Math.max(0, Math.round((end - Date.now()) / 1000));
      timer.textContent = Math.floor(left / 60) + ':' + ('0' + (left % 60)).slice(-2) + ' left';
      if (left <= 0 && form && !form.dataset.sent) { form.dataset.sent = '1'; form.submit(); return; }
      window.setTimeout(tick, 1000);
    };
    tick();
  }
  var rz = document.getElementById('tm-razorpay');
  if (rz && window.Razorpay) {
    rz.addEventListener('click', function () {
      var opts = JSON.parse(rz.getAttribute('data-options'));
      opts.handler = function (resp) {
        var f = document.getElementById('tm-razorpay-done');
        f.razorpay_order_id.value = resp.razorpay_order_id;
        f.razorpay_payment_id.value = resp.razorpay_payment_id;
        f.razorpay_signature.value = resp.razorpay_signature;
        f.submit();
      };
      new window.Razorpay(opts).open();
    });
  }
})();
