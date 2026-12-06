/*
 * Website admin → Shop → "Add an item" (and Study library → "Upload a PDF"): uploads the item's file (any type, 0 bytes to 3 GB) in parts of
 * a few MB each, so the hosting's own upload limit does not matter; a lost part is sent again, and after
 * a lost connection the upload goes on from where the server is. When the file is up, the form is sent.
 */
(function () {
  "use strict";

  var PART_TRIES = 5;

  function sleep(ms) { return new Promise(function (ok) { setTimeout(ok, ms); }); }

  function size(n) {
    if (n >= 1073741824) return (n / 1073741824).toFixed(2) + " GB";
    if (n >= 1048576) return (n / 1048576).toFixed(1) + " MB";
    if (n >= 1024) return Math.round(n / 1024) + " KB";
    return n + " bytes";
  }

  function post(data) {
    return fetch("admin.php", { method: "POST", body: data, credentials: "same-origin", headers: { "Accept": "application/json" } })
      .then(function (r) {
        var type = r.headers.get("Content-Type") || "";
        if (type.indexOf("application/json") === -1) {
          throw new Error("You were signed out, or the page had expired. Reload the page and try again.");
        }
        return r.json();
      });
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

    async function upload(file) {
      var offset = 0, id = "", since = Date.now();
      do {
        var end = Math.min(file.size, offset + chunkBytes), res = null, lastError = null;
        for (var tries = 0; tries < PART_TRIES; tries++) {
          var d = data({ upload: id, offset: String(offset), total: String(file.size) });
          if (file.size > 0) d.append("chunk", file.slice(offset, end), "part.bin");
          try {
            res = await post(d);
          } catch (e) {
            lastError = e;
            if (/signed out/.test(e.message)) throw e;
            say("The connection was lost; sending this part again…");
            await sleep(2000 * (tries + 1));
            continue;
          }
          if (res.ok || typeof res.have === "number") break;
          throw new Error(res.message || "The file could not be uploaded.");
        }
        if (!res) throw lastError || new Error("The file could not be uploaded. Please check the internet connection.");
        id = res.upload || id;
        offset = res.have;
        var secs = Math.max(1, (Date.now() - since) / 1000);
        show(offset, file.size);
        say("Uploading… " + size(offset) + " of " + size(file.size) + " (" + (file.size ? Math.floor(offset * 100 / file.size) : 100) +
            "%, " + size(offset / secs) + "/s). Please keep this page open.");
        if (res.done) return id;
      } while (offset < file.size || file.size === 0);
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
