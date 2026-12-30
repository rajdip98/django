/*
 * Website admin → Exams → an exam → "Add questions": two upload boxes.
 *   1. Question paper PDF   Read with AI: admin.php asks the AI (Google Gemini and/or Claude: when one
 *                           fails or is busy, the other one is asked) for the questions, a batch at a time.
 *                           Read the questions: pdf.js (assets/pdfjs, runs in the browser) takes the text
 *                           out of a typed PDF, and admin.php finds the numbered questions in it.
 *   2. Answer key PDF       Add answers with AI: the AI matches the key to the exam's questions.
 *                           Read the answers: pdf.js takes the text out, and admin.php reads "1. b  2. c …".
 * The PDF is uploaded to the server once; the next batches only name it. A big PDF (up to 2 GB) is sent
 * in parts of a few MB each, so the hosting's own upload limit does not matter; a lost part is sent again.
 * When a free plan's per-minute limit is reached (and the other AI cannot help), the page waits and goes on;
 * while the server is still passing a big PDF on to Gemini, the page asks again at once.
 */
(function () {
  "use strict";

  var base = document.currentScript ? document.currentScript.src : location.href;
  var MAX_ROUNDS = 100;    // batches of questions (50 each) for one PDF
  var MAX_WAITS = 6;      // waits in a row for the AI's per-minute limit
  var MAX_UPLOADING = 400; // steps while the server passes a big PDF on to Gemini
  var PART_TRIES = 4;      // tries for each part of a big PDF
  var pdfjsReady = null;

  function pdfjs() {
    if (!pdfjsReady) {
      pdfjsReady = import(new URL("pdfjs/pdf.min.js", base).href).then(function (lib) {
        lib.GlobalWorkerOptions.workerSrc = new URL("pdfjs/pdf.worker.min.js", base).href;
        return lib;
      });
    }
    return pdfjsReady;
  }

  /* The text of a typed PDF, pages separated by \f. */
  async function pdfText(file, say) {
    var lib = await pdfjs();
    var doc = await lib.getDocument({ data: new Uint8Array(await file.arrayBuffer()), isEvalSupported: false }).promise;
    var pages = [];
    for (var n = 1; n <= doc.numPages; n++) {
      say("Reading page " + n + " of " + doc.numPages + "…");
      var page = await doc.getPage(n);
      var content = await page.getTextContent();
      var text = "", lastY = null;
      content.items.forEach(function (item) {
        if (typeof item.str !== "string") return;
        var y = item.transform ? item.transform[5] : null;
        if (lastY !== null && y !== null && Math.abs(y - lastY) > 2 && !/\n$/.test(text)) text += "\n";
        else if (text && !/[\s\n]$/.test(text) && item.str && !/^\s/.test(item.str)) text += " ";
        text += item.str;
        if (item.hasEOL) text += "\n";
        lastY = y;
      });
      pages.push(text);
    }
    return pages.join("\f");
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

  function sleep(ms) { return new Promise(function (ok) { setTimeout(ok, ms); }); }

  function seconds(since) { return Math.round((Date.now() - since) / 1000); }

  var running = 0;
  window.addEventListener("beforeunload", function (e) {
    if (running) { e.preventDefault(); e.returnValue = ""; }
  });

  function setUp(box) {
    var kind = box.getAttribute("data-pdf-import");          // "questions" or "answers"
    var form = box.querySelector("form");
    var fileInput = form.querySelector("input[type=file]");
    var status = box.querySelector("[data-import-status]");
    var buttons = form.querySelectorAll("button[data-mode]");
    var maxBytes = parseInt(box.getAttribute("data-max-bytes"), 10) || 0;
    var chunkBytes = parseInt(box.getAttribute("data-chunk-bytes"), 10) || 0;

    function say(text, error) {
      status.hidden = false;
      status.className = "notice admin-progress " + (error ? "admin-error" : "notice-info");
      status.textContent = text;
    }

    function done(ok, headline, problems, extra) {
      say("");
      status.className = "notice admin-progress " + (ok ? "admin-ok" : "admin-error");
      var p = document.createElement("p");
      p.style.margin = "0";
      p.textContent = headline + (extra ? " " + extra : "");
      status.appendChild(p);
      if (problems && problems.length) {
        var list = document.createElement("ul");
        list.className = "small";
        problems.slice(0, 15).forEach(function (pr) {
          var li = document.createElement("li");
          li.textContent = (pr[0] ? "Question " + pr[0] + ": " : "") + pr[1];
          list.appendChild(li);
        });
        if (problems.length > 15) {
          var more = document.createElement("li");
          more.textContent = "… and " + (problems.length - 15) + " more";
          list.appendChild(more);
        }
        var head = document.createElement("p");
        head.className = "small";
        head.style.margin = "8px 0 0";
        head.textContent = kind === "questions" ? "Not added (fix them by hand with “Type one question”):"
                                                : "Not changed (edit them by hand below):";
        status.appendChild(head);
        status.appendChild(list);
      }
      if (ok) {
        var link = document.createElement("a");
        link.className = "btn btn-primary btn-sm";
        link.href = location.pathname + location.search + "#questions";
        link.textContent = "See the questions";
        link.addEventListener("click", function (e) { e.preventDefault(); location.hash = "questions"; location.reload(); });
        var row = document.createElement("p");
        row.style.margin = "10px 0 0";
        row.appendChild(link);
        status.appendChild(row);
      }
    }

    function data(action) {
      var d = new FormData();
      d.append("csrf", form.elements.csrf.value);
      d.append("exam", form.elements.exam.value);
      d.append("action", action);
      ["answers_later", "missing_only"].forEach(function (name) {
        if (form.elements[name] && form.elements[name].checked) d.append(name, "1");
      });
      return d;
    }

    function busy(on) {
      buttons.forEach(function (b) { b.disabled = on; });
      fileInput.disabled = on;
      running += on ? 1 : -1;
    }

    function mb(bytes) { return bytes >= 1048576 ? (bytes / 1048576).toFixed(bytes >= 104857600 ? 0 : 1) + " MB" : Math.max(1, Math.round(bytes / 1024)) + " KB"; }

    /* Sends a big PDF to the server in parts; afterwards the steps only name it (upload.id). */
    async function sendInParts(upload) {
      var file = upload.file, offset = 0, id = "", since = Date.now();
      while (offset < file.size) {
        var end = Math.min(file.size, offset + chunkBytes), res = null, lastError = null;
        for (var tries = 0; tries < PART_TRIES; tries++) {
          var d = data("upload_chunk");
          d.append("upload", id);
          d.append("offset", String(offset));
          d.append("total", String(file.size));
          d.append("chunk", file.slice(offset, end), "part.pdf");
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
          throw new Error(res.message || "The PDF could not be uploaded.");
        }
        if (!res) throw lastError || new Error("The PDF could not be uploaded. Please check the internet connection.");
        id = res.upload || id;
        offset = res.have;       // after a lost part: go on from where the server is
        var secs = Math.max(1, seconds(since));
        say("Uploading the PDF… " + mb(offset) + " of " + mb(file.size) + " (" + Math.floor(offset * 100 / file.size) + "%, " +
            mb(offset / secs) + "/s). Please keep this page open.");
        if (res.done) break;
      }
      upload.id = id;
    }

    /* Sends one step; when the AI asks to wait, counts down and sends it again. */
    async function step(make, upload, progress) {
      if (!upload.id && chunkBytes && upload.file.size > chunkBytes) await sendInParts(upload);
      for (var waits = 0, uploading = 0; ; ) {
        var d = make();
        if (upload.id) d.append("upload", upload.id);
        else d.append("pdf", upload.file);
        var res = await post(d);
        if (res.upload) upload.id = res.upload;
        if (res.ok || !res.retry_after) return res;
        if (res.uploading && uploading < MAX_UPLOADING) {
          // The server is still passing the PDF on to Gemini: ask again at once.
          uploading++;
          say(res.message + " (" + progress() + "; keep this page open)");
          continue;
        }
        if (++waits > MAX_WAITS) return res;
        for (var left = res.retry_after; left > 0; left--) {
          say(res.message + " " + left + " s… (" + progress() + "; keep this page open)");
          await sleep(1000);
        }
      }
    }

    function aiNote(names) {
      var list = Object.keys(names);
      return list.length ? " Read by " + list.join(" and ") + "." : "";
    }

    async function questionsWithAI(file) {
      var added = 0, read = 0, problems = [], after = "", upload = { file: file, id: "" }, names = {}, since = Date.now();
      var later = form.elements.answers_later && form.elements.answers_later.checked;
      for (var round = 0; round < MAX_ROUNDS; round++) {
        say(round === 0 ? "Sending the PDF to the AI… reading the first questions."
                        : "The AI is reading… " + read + " question(s) so far (" + seconds(since) + " s). Please keep this page open.");
        var res = await step(function () {
          var d = data("import_ai");
          d.append("start", String(read + 1));
          d.append("after", after);
          return d;
        }, upload, function () { return read + " question(s) so far"; });
        if (!res.ok) {
          if (added) { done(true, added + " question(s) added.", problems, "Then the AI stopped: " + res.message); return; }
          throw new Error(res.message || "The AI could not read this PDF.");
        }
        if (res.ai) names[res.ai] = 1;
        added += res.added;
        read += res.read;
        problems = problems.concat(res.problems || []);
        if (res.finished) break;
        after = res.after;
      }
      done(added > 0, added ? added + " question(s) added in " + seconds(since) + " s." : "No questions were added.", problems,
        added ? (later ? "Now add their answers with the answer key PDF (box 2)." : "Check them below (the AI may get an answer wrong), then open the exam for students.") + aiNote(names) : "");
    }

    async function answersWithAI(file) {
      var changed = 0, checked = 0, total = 0, from = 0, problems = [], upload = { file: file, id: "" }, names = {}, since = Date.now();
      for (var round = 0; round < MAX_ROUNDS; round++) {
        say(round === 0 ? "Sending the answer key to the AI… matching the answers."
                        : "The AI is matching answers… " + checked + " of " + total + " questions checked (" + seconds(since) + " s).");
        var res = await step(function () {
          var d = data("answers_ai");
          d.append("from", String(from));
          return d;
        }, upload, function () { return changed + " answer(s) so far"; });
        if (!res.ok) {
          if (changed) { done(true, changed + " answer(s) added.", problems, "Then the AI stopped: " + res.message); return; }
          throw new Error(res.message || "The AI could not read this answer key.");
        }
        if (res.ai) names[res.ai] = 1;
        changed += res.changed;
        checked = res.checked || checked;
        total = res.total || total;
        problems = problems.concat(res.problems || []);
        if (res.finished) break;
        from = res.from;
      }
      done(changed > 0, changed ? changed + " answer(s) added in " + seconds(since) + " s." : "No answers were found for these questions.", problems,
        changed ? "Check them below, then open the exam for students." + aiNote(names) : "");
    }

    async function withoutAI(file) {
      var all = await pdfText(file, say);
      if (all.replace(/\s/g, "").length < 5) {
        throw new Error("This PDF has no text in it (it is a scanned picture). " +
          (form.querySelector('[data-mode="ai"]') ? "Use the AI button instead." : "Add an AI key in Settings to read scanned PDFs."));
      }
      // The text of a very big PDF is sent in pieces (whole pages each), so it stays below the server's upload limit.
      var pieces = [], piece = "", limit = Math.max(200000, Math.floor((chunkBytes || 4194304) / 2));
      all.split("\f").forEach(function (pageText) {
        if (piece && piece.length + pageText.length > limit) { pieces.push(piece); piece = ""; }
        piece += (piece ? "\f" : "") + pageText;
      });
      pieces.push(piece);
      var added = 0, changed = 0, found = 0, problems = [], message = "";
      for (var i = 0; i < pieces.length; i++) {
        say((kind === "questions" ? "Finding the questions…" : "Finding the answers…") + (pieces.length > 1 ? " (part " + (i + 1) + " of " + pieces.length + ")" : ""));
        var d = data(kind === "questions" ? "import_text" : "answers_text");
        d.append("ajax", "1");
        d.append("text", pieces[i]);
        var res = await post(d);
        added += res.added || 0;
        changed += res.changed || 0;
        found += res.found || 0;
        problems = problems.concat(res.problems || []);
        message = res.message || message;
      }
      if (kind === "questions") {
        done(added > 0, added ? added + " question(s) added." : "No questions were added.", problems, added ? "" : message);
      } else {
        done(changed > 0, changed ? changed + " answer(s) added (" + found + " found in the key)." : "No answers were added.",
          problems, changed ? "Check them below, then open the exam for students." : (message || ""));
      }
    }

    buttons.forEach(function (button) {
      button.addEventListener("click", function (ev) {
        ev.preventDefault();                                    // the page stays: the PDF is read here, not sent as a form
        var file = fileInput.files && fileInput.files[0];
        if (!file) { say("Choose a PDF file first.", true); fileInput.focus(); return; }
        if (!/\.pdf$/i.test(file.name) && file.type !== "application/pdf") { say("Please choose a PDF file.", true); return; }
        if (maxBytes && file.size > maxBytes) { say("This PDF is too big (up to " + (maxBytes >= 1073741824 ? Math.round(maxBytes / 1073741824) + " GB" : Math.round(maxBytes / 1048576) + " MB") + "). Split it into smaller PDFs.", true); return; }
        var ai = button.getAttribute("data-mode") === "ai";
        busy(true);
        (ai ? (kind === "questions" ? questionsWithAI(file) : answersWithAI(file)) : withoutAI(file))
          .catch(function (e) { say(e && e.message ? e.message : "Something went wrong. Please try again.", true); })
          .then(function () { busy(false); });
      });
    });
  }

  document.querySelectorAll("[data-pdf-import]").forEach(setUp);
})();
