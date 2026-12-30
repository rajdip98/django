/* Question forms and CSV upload preview. The server checks every question
   again (type, options, answer, marks) and the bank's owner and locks. */
(function () {
  'use strict';

  // Show the option fields only for multiple choice.
  Array.prototype.forEach.call(document.querySelectorAll('select[name=qtype]'), function (sel) {
    var form = sel.form;
    function sync() {
      var opts = form.querySelector('[data-mcq-options]');
      var tf = form.querySelector('[data-tf-hint]');
      if (opts) {
        opts.classList.toggle('tm-hidden', sel.value !== 'mcq');
        Array.prototype.forEach.call(opts.querySelectorAll('input'), function (i) { i.disabled = sel.value !== 'mcq'; });
      }
      if (tf) { tf.classList.toggle('tm-hidden', sel.value !== 'true_false'); }
    }
    sel.addEventListener('change', sync);
    sync();
  });

  // CSV preview before uploading (reads the file in the browser only).
  var input = document.querySelector('input[type=file][data-csv-preview]');
  var out = document.getElementById('tm-csv-preview');
  if (input && out && window.FileReader) {
    input.addEventListener('change', function () {
      out.textContent = '';
      var file = input.files && input.files[0];
      if (!file) { return; }
      if (!/\.csv$/i.test(file.name)) { out.textContent = 'Please choose a .csv file.'; return; }
      if (file.size > 2 * 1024 * 1024) { out.textContent = 'The file is larger than 2 MB.'; return; }
      var reader = new FileReader();
      reader.onload = function () {
        var lines = String(reader.result).split(/\r?\n/).filter(function (l) { return l.trim() !== ''; });
        var header = (lines[0] || '').replace(/^\uFEFF/, '');
        out.textContent = 'Columns: ' + header + ' — ' + Math.max(0, lines.length - 1) + ' question rows found. Press "Upload" to add them (the server checks each row).';
      };
      reader.readAsText(file.slice(0, 2 * 1024 * 1024));
    });
  }
})();
