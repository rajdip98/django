/*
 * Website admin → Exams → an exam → "Upload a PDF of questions".
 *   Read with AI:         the PDF is sent to admin.php, which asks the AI (Google Gemini, free, or Claude)
 *                         for the questions, a batch at a time (each batch is one request, so none runs
 *                         too long). When Gemini's free per-minute limit is reached, the page waits and goes on.
 *   Read the questions:   pdf.js (assets/pdfjs, runs in the browser) takes the text out of the PDF,
 *                         and admin.php reads the numbered questions and the answer key from it.
 */
(function () {
  "use strict";

  var base = document.currentScript ? document.currentScript.src : location.href;
  var box = document.querySelector("[data-pdf-import]");
  if (!box) return;
  var form = box.querySelector("form");
  var fileInput = form.querySelector("input[type=file]");
  var status = box.querySelector("[data-import-status]");
  var buttons = form.querySelectorAll("button[data-mode]");
  var MAX_ROUNDS = 30;
  var MAX_WAITS = 6;      // waits in a row for the AI's per-minute limit

  function say(text, error) {
    status.hidden = false;
    status.className = "notice admin-progress " + (error ? "admin-error" : "notice-info");
    status.textContent = text;
  }

  function done(added, problems, extra) {
    say("");
    status.className = "notice admin-progress " + (added ? "admin-ok" : "admin-error");
    var p = document.createElement("p");
    p.style.margin = "0";
    p.textContent = (added ? added + " question(s) added." : "No questions were added.") + (extra ? " " + extra : "");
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
        more.textContent = "… and " + (problems.length - 15) + " more not added";
        list.appendChild(more);
      }
      var head = document.createElement("p");
      head.className = "small";
      head.style.margin = "8px 0 0";
      head.textContent = "Not added (fix them by hand with “Type one question”):";
      status.appendChild(head);
      status.appendChild(list);
    }
    if (added) {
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

  function base_data(action) {
    var data = new FormData();
    data.append("csrf", form.elements.csrf.value);
    data.append("exam", form.elements.exam.value);
    data.append("action", action);
    return data;
  }

  function busy(on) {
    buttons.forEach(function (b) { b.disabled = on; });
    fileInput.disabled = on;
  }

  window.addEventListener("beforeunload", function (e) {
    if (fileInput.disabled) { e.preventDefault(); e.returnValue = ""; }
  });

  async function withAI(file) {
    var added = 0, read = 0, problems = [], upload = "", after = "", waits = 0;
    for (var round = 0; round < MAX_ROUNDS; round++) {
      say(round === 0 ? "Sending the PDF to the AI… reading the first questions (this takes about a minute)."
                      : "The AI is reading… " + read + " question(s) so far. Please keep this page open.");
      var data = base_data("import_ai");
      data.append("start", String(read + 1));
      data.append("after", after);
      if (upload) data.append("upload", upload);
      else data.append("pdf", file);
      var res = await post(data);
      if (!res.ok && res.retry_after && waits < MAX_WAITS) {
        // Gemini's free plan allows a few requests a minute: wait, then send the same step again.
        waits++;
        upload = res.upload || upload;
        for (var left = res.retry_after; left > 0; left--) {
          say(res.message + " " + left + " s… (" + read + " question(s) so far; keep this page open)");
          await new Promise(function (ok) { setTimeout(ok, 1000); });
        }
        round--;
        continue;
      }
      if (!res.ok) {
        if (added) { done(added, problems, "Then the AI stopped: " + res.message); return; }
        throw new Error(res.message || "The AI could not read this PDF.");
      }
      waits = 0;
      added += res.added;
      read += res.read;
      problems = problems.concat(res.problems || []);
      if (res.finished) break;
      upload = res.upload;
      after = res.after;
    }
    done(added, problems, added ? "Check them below (the AI may get an answer wrong), then open the exam for students." : "");
  }

  async function withoutAI(file) {
    say("Reading the PDF…");
    var pdfjs = await import(new URL("pdfjs/pdf.min.js", base).href);
    pdfjs.GlobalWorkerOptions.workerSrc = new URL("pdfjs/pdf.worker.min.js", base).href;
    var doc = await pdfjs.getDocument({ data: new Uint8Array(await file.arrayBuffer()), isEvalSupported: false }).promise;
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
    var all = pages.join("\f");
    if (all.replace(/\s/g, "").length < 20) {
      throw new Error("This PDF has no text in it (it is a scanned picture). " +
        (form.querySelector('[data-mode="ai"]') ? "Use “Read with AI” instead." : "Add an AI key in Settings to read scanned papers, or type the questions."));
    }
    say("Finding the questions…");
    var data = base_data("import_text");
    data.append("ajax", "1");
    data.append("text", all);
    var res = await post(data);
    done(res.added || 0, res.problems || [], res.added ? "" : res.message);
  }

  buttons.forEach(function (button) {
    button.addEventListener("click", function () {
      var file = fileInput.files && fileInput.files[0];
      if (!file) { say("Choose a PDF file first.", true); fileInput.focus(); return; }
      if (!/\.pdf$/i.test(file.name) && file.type !== "application/pdf") { say("Please choose a PDF file.", true); return; }
      busy(true);
      (button.getAttribute("data-mode") === "ai" ? withAI(file) : withoutAI(file))
        .catch(function (e) { say(e && e.message ? e.message : "Something went wrong. Please try again.", true); })
        .then(function () { busy(false); });
    });
  });
})();
