/*
 * Website admin → Shop → "Add an item" / "Video courses" (and Study library → "Upload a PDF"): uploads the item's
 * file (any type, up to 10 GB) in parts, so the hosting's own upload limit does not matter.
 *
 * - Four parts go up at the same time. Parts start at 4 MB and grow (up to the server's limit) while the
 *   connection is fast, and shrink again when it is slow, so a fast line is not held back by many small
 *   requests and a slow one does not lose a big part.
 * - A part is only given up when nothing has moved for a while (not after a fixed time), and it is sent
 *   again after a short wait that grows; while the device is offline the upload waits for the connection.
 * - The page remembers the upload: if it breaks off (the connection, a reload, a sleeping laptop), choosing
 *   the same file and pressing the button again carries on from where it stopped instead of starting over.
 * - The screen is kept awake while a file goes up (where the browser allows it).
 * When the file is up, the form is sent.
 */
(function () {
  "use strict";

  var PART_TRIES = 10;          // tries for each part
  var PARALLEL = 4;             // parts sent at the same time
  var START_BYTES = 4194304;    // the first parts are 4 MB …
  var MIN_BYTES = 524288;       // … never under 512 KB …
  var STALL_MS = 60000;         // a part whose bytes have not moved for a minute is sent again
  var ANSWER_MS = 120000;       // the server has two minutes to answer once a part is in
  var REMEMBER = "sco-upload:"; // localStorage: file → upload id on the server (kept a day there)

  function sleep(ms) { return new Promise(function (ok) { setTimeout(ok, ms); }); }

  function size(n) {
    if (n >= 1073741824) return (n / 1073741824).toFixed(2) + " GB";
    if (n >= 1048576) return (n / 1048576).toFixed(1) + " MB";
    if (n >= 1024) return Math.round(n / 1024) + " KB";
    return Math.round(n) + " bytes";
  }

  function store(key, value) {
    try {
      if (value === undefined) localStorage.removeItem(key);
      else if (value === null) return localStorage.getItem(key);
      else localStorage.setItem(key, value);
    } catch (e) { /* private mode: no resume, the upload still works */ }
    return null;
  }

  function problem(text, how) {
    var e = new Error(text);
    if (how) e[how] = true;
    return e;
  }

  // Sends one request. onSent(bytes) is told how far the part has gone. Fails with .retry (send again),
  // .tooBig (the server will not take a part this big) or .final (stop: signed out, page expired).
  function post(data, onSent) {
    return new Promise(function (ok, fail) {
      var x = new XMLHttpRequest(), timer = 0, settled = false;
      function end(err, res) {
        if (settled) return;
        settled = true;
        clearTimeout(timer);
        if (err) fail(err); else ok(res);
      }
      function wait(ms, why) {
        clearTimeout(timer);
        timer = setTimeout(function () { end(problem(why, "retry")); x.abort(); }, ms);
      }
      x.open("POST", "admin.php");
      x.setRequestHeader("Accept", "application/json");
      x.withCredentials = true;
      x.upload.onprogress = function (e) {
        if (onSent) onSent(e.loaded);
        wait(STALL_MS, "The connection stalled.");
      };
      x.upload.onload = function () { wait(ANSWER_MS, "The server did not answer in time."); };
      x.onerror = function () { end(problem("The connection was lost.", "retry")); };
      x.onabort = function () { end(problem("The connection was lost.", "retry")); };
      x.onload = function () {
        var type = x.getResponseHeader("Content-Type") || "", body = null;
        if (x.status === 413) return end(problem("The part was too big for the server.", "tooBig"));
        if (type.indexOf("application/json") !== -1) {
          try { body = JSON.parse(x.responseText); } catch (e) { body = null; }
        }
        if (!body) {
          if (x.status >= 500 || x.status === 0 || x.status === 408 || x.status === 429) {
            return end(problem("The server was busy (" + x.status + ").", "retry"));
          }
          return end(problem("You were signed out, or the page had expired. Reload the page and try again.", "final"));
        }
        if (!body.ok && (body.retry || x.status === 503)) return end(problem(body.message || "The server was busy.", "retry"));
        end(null, body);
      };
      wait(STALL_MS, "The connection stalled.");
      x.send(data);
    });
  }

  function online() {
    if (navigator.onLine !== false) return Promise.resolve();
    return new Promise(function (ok) { window.addEventListener("online", function () { ok(); }, { once: true }); });
  }

  var running = 0, wake = null;
  window.addEventListener("beforeunload", function (e) {
    if (running) { e.preventDefault(); e.returnValue = ""; }
  });
  function stayAwake(on) {
    try {
      if (on && !wake && navigator.wakeLock) {
        navigator.wakeLock.request("screen").then(function (w) { wake = w; }, function () {});
      } else if (!on && wake) {
        wake.release();
        wake = null;
      }
    } catch (e) { /* not offered: fine */ }
  }
  document.addEventListener("visibilitychange", function () {
    if (running && document.visibilityState === "visible") { wake = null; stayAwake(true); }   // the lock goes when the tab is hidden
  });

  document.querySelectorAll("[data-shop-upload]").forEach(function (box) {
    var form = box.querySelector("form");
    var input = box.querySelector("[data-upload-file]");
    var status = box.querySelector("[data-upload-status]");
    var bar = box.querySelector("[data-upload-bar]");
    var submit = box.querySelector("[data-upload-submit]");
    var maxBytes = Number(box.getAttribute("data-max-bytes")) || 3221225472;
    var action = box.getAttribute("data-chunk-action") || "shop_chunk";
    var biggest = Math.max(MIN_BYTES, Number(box.getAttribute("data-chunk-bytes")) || 2097152);
    var uploaded = false;

    function say(text, bad) {
      status.textContent = text;
      status.className = "small" + (bad ? " shop-bad" : "");
    }

    function show(done, total) {
      bar.hidden = false;
      bar.firstElementChild.style.width = (total ? Math.min(100, Math.floor(done * 100 / total)) : 100) + "%";
    }

    function data(fields) {
      var d = new FormData();
      d.append("csrf", form.elements.csrf.value);
      d.append("action", action);
      Object.keys(fields).forEach(function (k) { d.append(k, fields[k]); });
      return d;
    }

    function fileKey(file) {
      return REMEMBER + action + ":" + file.name + ":" + file.size + ":" + (file.lastModified || 0);
    }

    // Sends one part, again and again if the connection is lost (waits 1, 2, 4, 8… up to 30 s between tries).
    async function sendPart(id, offset, end, file, onSent) {
      var lastError = null;
      for (var tries = 0; tries < PART_TRIES; tries++) {
        if (navigator.onLine === false) {
          say("The internet connection is off; the upload goes on by itself when it is back…");
          await online();
        }
        var d = data({ upload: id, offset: String(offset), total: String(file.size) });
        if (file.size > 0) d.append("chunk", file.slice(offset, end), "part.bin");
        var res;
        try {
          res = await post(d, onSent);
        } catch (e) {
          if (e.final || e.tooBig) throw e;
          lastError = e;
          if (onSent) onSent(0);
          say("The connection was weak; sending a part again… (the upload goes on)");
          await sleep(Math.min(30000, 1000 * Math.pow(2, tries)) + Math.random() * 500);
          continue;
        }
        if (res.ok) return res;
        throw problem(res.message || "The file could not be uploaded.", "final");
      }
      throw problem("The upload stopped because the internet connection kept breaking. Press the button again: it carries on from " +
                    "where it stopped." + (lastError && lastError.message ? " (" + lastError.message + ")" : ""));
    }

    // Asks the server which parts of an earlier, broken-off upload of this file are already in.
    async function resumeFrom(file) {
      var id = store(fileKey(file), null);
      if (!id) return null;
      try {
        var res = await post(data({ ask: "1", upload: id, total: String(file.size) }));
        if (res.ok && res.upload === id) return res;
      } catch (e) { /* cannot tell: start again */ }
      store(fileKey(file), undefined);
      return null;
    }

    async function upload(file) {
      var since = Date.now(), sent = 0, startedAt = 0, flying = {}, chunk = Math.min(biggest, START_BYTES);
      function progress() {
        var moving = 0;
        Object.keys(flying).forEach(function (k) { moving += flying[k]; });
        var now = Math.min(file.size, sent + moving), secs = Math.max(1, (Date.now() - since) / 1000);
        var speed = (now - startedAt) / secs, left = speed > 0 ? (file.size - now) / speed : 0;
        show(now, file.size);
        say("Uploading… " + size(now) + " of " + size(file.size) + " (" + (file.size ? Math.floor(now * 100 / file.size) : 100) + "%, " +
            size(speed) + "/s" + (left > 90 ? ", about " + Math.round(left / 60) + " min left" : "") + "). Please keep this page open.");
      }

      // Which bytes still have to go: all of them, or what an earlier try did not send.
      var id = "", gaps = [];
      var before = await resumeFrom(file);
      if (before) {
        id = before.upload;
        if (before.done) return id;
        var at = 0;
        before.parts.sort(function (a, b) { return a[0] - b[0]; }).forEach(function (p) {
          if (p[0] > at) gaps.push([at, p[0]]);
          at = Math.max(at, p[0] + p[1]);
          sent += p[1];
        });
        if (at < file.size) gaps.push([at, file.size]);
        startedAt = sent;
        progress();
      } else {
        // The first part makes the upload on the server, so it goes alone.
        var first;
        for (;;) {
          var firstEnd = Math.min(file.size, chunk);
          try {
            first = await sendPart("", 0, firstEnd, file, function (n) { flying.first = n; progress(); });
            break;
          } catch (e) {
            if (!e.tooBig || chunk <= MIN_BYTES) throw e;
            biggest = chunk = Math.max(MIN_BYTES, Math.floor(chunk / 2));
          }
        }
        delete flying.first;
        id = first.upload;
        if (first.done) return id;
        store(fileKey(file), id);
        sent = Math.min(file.size, chunk);
        gaps.push([sent, file.size]);
        progress();
      }

      var done = false, failed = null, n = 0;
      function take() {
        while (gaps.length && !failed) {
          var g = gaps[0];
          if (g[0] >= g[1]) { gaps.shift(); continue; }
          var end = Math.min(g[1], g[0] + chunk), part = [g[0], end];
          g[0] = end;
          return part;
        }
        return null;
      }
      async function worker() {
        var part;
        while ((part = take())) {
          var key = "p" + (n++), t0 = Date.now();
          try {
            var res = await sendPart(id, part[0], part[1], file, function (b) { flying[key] = b; progress(); });
            delete flying[key];
            sent += part[1] - part[0];
            if (res.done) done = true;
            // Grow the parts while they go up quickly; shrink them when they crawl.
            var secs = (Date.now() - t0) / 1000;
            if (secs < 8 && part[1] - part[0] >= chunk) chunk = Math.min(biggest, chunk * 2);
            else if (secs > 45) chunk = Math.max(MIN_BYTES, Math.floor(chunk / 2));
            progress();
          } catch (e) {
            delete flying[key];
            if (e.tooBig && part[1] - part[0] > MIN_BYTES) {
              biggest = chunk = Math.max(MIN_BYTES, Math.floor((part[1] - part[0]) / 2));
              gaps.unshift(part);                 // send these bytes again, in smaller parts
              continue;
            }
            failed = failed || e;
          }
        }
      }
      var workers = [];
      for (var i = 0; i < PARALLEL; i++) workers.push(worker());
      await Promise.all(workers);
      if (failed) throw failed;
      if (!done) {
        // Every part went, but the last answer was lost: ask once more.
        var check = await resumeFrom(file);
        if (!check || !check.done) throw new Error("The upload did not finish. Press the button again: it carries on from where it stopped.");
      }
      store(fileKey(file), undefined);
      return id;
    }

    input.addEventListener("change", function () {
      uploaded = false;
      form.elements.upload.value = "";
      var file = input.files[0];
      if (!file) { say(""); bar.hidden = true; return; }
      if (file.size > maxBytes) { say("This file is " + size(file.size) + ". Files up to " + size(maxBytes) + " can be uploaded.", true); return; }
      if (input.accept.indexOf("pdf") !== -1 && !/\.pdf$/i.test(file.name)) { say("Please choose a PDF file.", true); return; }
      say(file.name + " (" + size(file.size) + ") – it is uploaded when you press the button." +
          (store(fileKey(file), null) ? " An earlier upload of this file broke off: it carries on from where it stopped." : ""));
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
      stayAwake(true);
      try {
        var id = await upload(file);
        form.elements.upload.value = id;
        form.elements.upload_name.value = file.name;
        uploaded = true;
        show(1, 1);
        say("Uploaded (" + size(file.size) + "). Saving…");
        running--;
        stayAwake(false);
        input.disabled = false;
        input.value = "";                          // the file is on the server: the form only names it
        form.submit();
      } catch (err) {
        running--;
        stayAwake(false);
        say(err.message, true);
        submit.disabled = false;
        input.disabled = false;
      }
    });
  });
})();
