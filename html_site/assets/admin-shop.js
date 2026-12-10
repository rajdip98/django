/*
 * Website admin → Shop → "Add an item" (and Study library → "Upload a PDF"): uploads the item's file (any type, up to 10 GB) in parts of
 * a few MB each, so the hosting's own upload limit does not matter. Three parts go up at the same time (faster
 * on most connections); a part that is lost or stalls is sent again after a short wait that grows, and while
 * the device is offline the upload waits for the connection. When the file is up, the form is sent.
 */
(function () {
  "use strict";

  var PART_TRIES = 8;          // tries for each part
  var PARALLEL = 3;            // parts sent at the same time
  var PART_TIMEOUT = 180000;   // a part that has not gone through in 3 minutes is sent again

  function sleep(ms) { return new Promise(function (ok) { setTimeout(ok, ms); }); }

  function size(n) {
    if (n >= 1073741824) return (n / 1073741824).toFixed(2) + " GB";
    if (n >= 1048576) return (n / 1048576).toFixed(1) + " MB";
    if (n >= 1024) return Math.round(n / 1024) + " KB";
    return n + " bytes";
  }

  function post(data) {
    var ctrl = window.AbortController ? new AbortController() : null;
    var timer = ctrl ? setTimeout(function () { ctrl.abort(); }, PART_TIMEOUT) : 0;
    return fetch("admin.php", { method: "POST", body: data, credentials: "same-origin", headers: { "Accept": "application/json" }, signal: ctrl ? ctrl.signal : undefined })
      .then(function (r) {
        var type = r.headers.get("Content-Type") || "";
        if (type.indexOf("application/json") === -1) {
          if (!r.ok) throw new Error("The server was busy (" + r.status + ").");      // sent again
          var e = new Error("You were signed out, or the page had expired. Reload the page and try again.");
          e.final = true;
          throw e;
        }
        return r.json();
      })
      .finally(function () { clearTimeout(timer); });
  }

  function online() {
    if (navigator.onLine !== false) return Promise.resolve();
    return new Promise(function (ok) { window.addEventListener("online", function () { ok(); }, { once: true }); });
  }

  var running = 0;
  window.addEventListener("beforeunload", function (e) {
    if (running) { e.preventDefault(); e.returnValue = ""; }
  });

  document.querySelectorAll("[data-shop-upload]").forEach(function (box) {
    var form = box.querySelector("form");
    var input = box.querySelector("[data-upload-file]");
    var status = box.querySelector("[data-upload-status]");
    var bar = box.querySelector("[data-upload-bar]");
    var submit = box.querySelector("[data-upload-submit]");
    var maxBytes = Number(box.getAttribute("data-max-bytes")) || 3221225472;
    var chunkBytes = Number(box.getAttribute("data-chunk-bytes")) || 2097152;
    var uploaded = false;

    function say(text, bad) {
      status.textContent = text;
      status.className = "small" + (bad ? " shop-bad" : "");
    }

    function show(done, total) {
      bar.hidden = false;
      bar.firstElementChild.style.width = (total ? Math.floor(done * 100 / total) : 100) + "%";
    }

    function data(fields) {
      var d = new FormData();
      d.append("csrf", form.elements.csrf.value);
      d.append("action", box.getAttribute("data-chunk-action") || "shop_chunk");
      Object.keys(fields).forEach(function (k) { d.append(k, fields[k]); });
      return d;
    }

    // Sends one part, again and again if the connection is lost (waits 1, 2, 4, 8… s between tries).
    async function sendPart(id, offset, end, file) {
      var lastError = null;
      for (var tries = 0; tries < PART_TRIES; tries++) {
        if (navigator.onLine === false) {
          say("The internet connection is off; the upload goes on when it is back…");
          await online();
        }
        var d = data({ upload: id, offset: String(offset), total: String(file.size) });
        if (file.size > 0) d.append("chunk", file.slice(offset, end), "part.bin");
        var res;
        try {
          res = await post(d);
        } catch (e) {
          if (e.final) throw e;
          lastError = e;
          say("The connection was lost; sending this part again…");
          await sleep(Math.min(30000, 1000 * Math.pow(2, tries)));
          continue;
        }
        if (res.ok) return res;
        throw new Error(res.message || "The file could not be uploaded.");
      }
      throw new Error("The file could not be uploaded. Please check the internet connection and try again." +
                      (lastError && lastError.message ? " (" + lastError.message + ")" : ""));
    }

    async function upload(file) {
      var since = Date.now(), sent = 0;
      function progress() {
        var secs = Math.max(1, (Date.now() - since) / 1000);
        show(sent, file.size);
        say("Uploading… " + size(sent) + " of " + size(file.size) + " (" + (file.size ? Math.floor(sent * 100 / file.size) : 100) +
            "%, " + size(sent / secs) + "/s). Please keep this page open.");
      }
      // The first part makes the upload on the server; the rest go up a few at a time.
      var firstEnd = Math.min(file.size, chunkBytes);
      var first = await sendPart("", 0, firstEnd, file);
      var id = first.upload;
      sent = firstEnd;
      progress();
      if (first.done) return id;
      var queue = [], done = false, failed = null;
      for (var o = firstEnd; o < file.size; o += chunkBytes) queue.push(o);
      async function worker() {
        while (queue.length && !failed) {
          var offset = queue.shift(), end = Math.min(file.size, offset + chunkBytes);
          try {
            var res = await sendPart(id, offset, end, file);
            sent += end - offset;
            if (res.done) done = true;
            progress();
          } catch (e) {
            failed = failed || e;
          }
        }
      }
      var workers = [];
      for (var i = 0; i < PARALLEL; i++) workers.push(worker());
      await Promise.all(workers);
      if (failed) throw failed;
      if (!done) throw new Error("The upload did not finish. Please try again.");
      return id;
    }

    input.addEventListener("change", function () {
      uploaded = false;
      form.elements.upload.value = "";
      var file = input.files[0];
      if (!file) { say(""); bar.hidden = true; return; }
      if (file.size > maxBytes) { say("This file is " + size(file.size) + ". Files up to " + size(maxBytes) + " can be uploaded.", true); return; }
      if (input.accept.indexOf("pdf") !== -1 && !/\.pdf$/i.test(file.name)) { say("Please choose a PDF file.", true); return; }
      say(file.name + " (" + size(file.size) + ") – it is uploaded when you press the button.");
    });

    form.addEventListener("submit", async function (e) {
      var file = input.files[0];
      if (!file || uploaded) return;               // no new file, or already up: the form goes as it is
      e.preventDefault();
      if (file.size > maxBytes) { say("Files up to " + size(maxBytes) + " can be uploaded.", true); return; }
      if (input.accept.indexOf("pdf") !== -1 && !/\.pdf$/i.test(file.name)) { say("Please choose a PDF file.", true); return; }
      submit.disabled = true;
      input.disabled = true;
      running++;
      try {
        var id = await upload(file);
        form.elements.upload.value = id;
        form.elements.upload_name.value = file.name;
        uploaded = true;
        say("Uploaded (" + size(file.size) + "). Saving…");
        running--;
        input.disabled = false;
        input.value = "";                          // the file is on the server: the form only names it
        form.submit();
      } catch (err) {
        running--;
        say(err.message, true);
        submit.disabled = false;
        input.disabled = false;
      }
    });
  });
})();
