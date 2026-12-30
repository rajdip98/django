/*
 * Student Cart Online – website settings.
 *
 * Edit the values below, save, and upload this file again. Nothing else needs changing.
 *
 *   email      Help email address shown on the contact page and in the footer.
 *              Messages from the contact form are sent by contact.php (any cPanel host):
 *              they are saved and emailed to the address in contact-settings.php.
 *   phone      Phone number shown on the contact page, e.g. "+91 98765 43210".
 *   whatsapp   WhatsApp number with country code and no spaces or +, e.g. "919876543210".
 *   notice     Short announcement shown in a bar at the top of every page ("" for none).
 *   logo       Set by the website admin (Settings → Logo) when a logo is uploaded; "" shows the drawn cap.
 *   logo_name  "0" hides the website's name beside the uploaded logo.
 *   developer        The developer's name, shown at the bottom of every page and on the About page ("" hides it).
 *   developer_phone  The developer's phone number, shown beside the name.
 *
 * The website admin (admin.html → Settings) changes these values for you, and puts them back
 * if this file is uploaded again.
 */
var SITE = {
  email: "",
  phone: "",
  whatsapp: "",
  notice: "",
  logo: "",
  logo_name: "",
  developer: "",
  developer_phone: ""
};

(function () {
  "use strict";

  function ready(fn) {
    if (document.readyState !== "loading") fn();
    else document.addEventListener("DOMContentLoaded", fn);
  }

  function el(tag, className, text) {
    var e = document.createElement(tag);
    if (className) e.className = className;
    if (text !== undefined) e.textContent = text;
    return e;
  }

  ready(function () {
    // The logo uploaded in the website admin (Settings → Logo), in place of the drawn cap.
    if (/^[a-f0-9]{16}\.(png|jpg|webp)$/.test(SITE.logo || "")) {
      document.querySelectorAll(".site-header .logo").forEach(function (a) {
        var svg = a.querySelector("svg"), name = a.querySelector("span");
        if (!svg) return;
        var img = el("img", "logo-img");
        img.src = "logo.php?v=" + SITE.logo.slice(0, 16);
        img.alt = "";
        img.onerror = function () { img.replaceWith(svg); if (name) name.hidden = false; };   // the logo was removed meanwhile
        if (SITE.logo_name === "0" && name) {
          name.hidden = true;
          img.alt = name.textContent;
        }
        svg.replaceWith(img);
      });
    }

    // Menu: a logged-in student sees "My account" in place of Log in / Register.
    var signedIn = /(?:^|;\s*)sco_in=1/.test(document.cookie);
    if (signedIn) {
      document.querySelectorAll('.nav-links a[href="login.html"]').forEach(function (a) {
        a.href = "student.php";
        a.textContent = "My account";
        a.className = "btn btn-light btn-sm";
      });
      document.querySelectorAll('.nav-links a[href="register.html"]').forEach(function (a) {
        if (a.parentNode && a.parentNode.tagName === "LI") a.parentNode.hidden = true;
      });
    }

    // Log in page: after logging in, go back to the exam the student came from.
    var next = new URLSearchParams(location.search).get("next") || "";
    document.querySelectorAll("input[data-next]").forEach(function (input) {
      if (/^(exam\.php\?id=\d+|student\.php|exams\.html|library\.php|marksheet\.php|shop\.php(\?id=[a-f0-9]{16})?|order\.php\?id=[a-f0-9]{24})$/.test(next)) input.value = next;
    });

    // Board, class, subject and chapter: "Class 10" and "10" are the same class, "cbse" and "CBSE" the same board.
    // "Maths" and "Mathematics" are the same subject.
    var ALIAS = { maths: "mathematics", math: "mathematics", sst: "social science", "social studies": "social science", gk: "general knowledge" };
    var norm = function (v) {
      var s = String(v || "").toLowerCase().replace(/^\s*(class|std\.?|standard)\s*/, "").replace(/\s+/g, " ").trim();
      return ALIAS[s] || s;
    };
    var same = function (examValue, mine) { return !examValue || !mine || norm(examValue) === norm(mine); };
    var fitsClass = function (e, me) {           // the exam is for the student's board and class (or for all)
      return (!e.board || norm(e.board) === norm(me.board)) && (!e.class_level || norm(e.class_level) === norm(me.class_level));
    };
    var uniq = function (list) {              // once each; "Mathematics" is shown in place of "Maths"
      var seen = {}, out = [];
      list.forEach(function (v) {
        if (!v) return;
        var k = norm(v);
        if (!(k in seen)) { seen[k] = out.length; out.push(v); }
        else if (ALIAS[String(out[seen[k]]).toLowerCase().trim()] && !ALIAS[String(v).toLowerCase().trim()]) out[seen[k]] = v;
      });
      return out.sort(function (a, b) { return a.localeCompare(b); });
    };
    var fillOptions = function (select, values, emptyText, keep) {
      select.innerHTML = "";
      var first = el("option", "", emptyText);
      first.value = "";
      select.appendChild(first);
      var found = false;
      values.forEach(function (v) {
        var o = el("option", "", v);
        o.value = v;
        if (keep && norm(v) === norm(keep)) { o.selected = true; found = true; }
        select.appendChild(o);
      });
      if (keep && !found) {                       // the student's own choice stays, even if no exam has it yet
        var mine = el("option", "", keep);
        mine.value = keep;
        mine.selected = true;
        select.appendChild(mine);
      }
    };

    // Register page: board and class are needed for school students; the subject and chapter are one of
    // each, or "All subjects" / "All chapters" (every exam of the class). The subject list puts the subjects
    // of the open exams of the chosen board and class first, then the usual school subjects of that class;
    // the chapter list has the chapters of the open exams of that subject.
    var regChoice = document.querySelector("[data-reg-choice]");
    if (regChoice) {
      var regForm = regChoice.closest("form");
      var typeSel = regForm.querySelector("#learner_type");
      var setNeeded = function () {
        var school = !typeSel || typeSel.value === "school";
        regChoice.querySelectorAll("[data-school-only]").forEach(function (f) { f.required = school; });
      };
      if (typeSel) typeSel.addEventListener("change", setNeeded);
      setNeeded();
      var rf = regForm.elements;
      var JUNIOR = ["Mathematics", "Science", "English", "Hindi", "Bengali", "Social Science", "Computer Science", "General Knowledge"];
      var SENIOR = ["Physics", "Chemistry", "Biology", "Mathematics", "English", "Hindi", "Bengali", "Computer Science",
                    "Accountancy", "Business Studies", "Economics", "History", "Geography", "Political Science"];
      var regExams = [];
      var regFits = function () {
        var me = { board: rf.board.value, class_level: rf.class_level.value };
        return regExams.filter(function (e) { return fitsClass(e, me); });
      };
      var regChapters = function () {
        if (!rf.chapter) return;
        var subject = rf.subject.value;
        var chapters = subject ? uniq(regFits().filter(function (e) { return same(e.subject, subject); }).map(function (e) { return e.chapter; })) : [];
        fillOptions(rf.chapter, chapters, "All chapters", subject ? rf.chapter.value : "");
        rf.chapter.disabled = !subject;
      };
      var regSubjects = function () {
        var me = { class_level: rf.class_level.value };
        var fromExams = uniq(regFits().map(function (e) { return e.subject; }));
        var usual = me.class_level === "" ? JUNIOR.concat(SENIOR) : (parseInt(me.class_level, 10) >= 11 ? SENIOR : JUNIOR);
        var list = [], seen = {};
        fromExams.concat(usual).forEach(function (v) {
          if (!v || seen[norm(v)]) return;
          seen[norm(v)] = 1;
          var plain = usual.filter(function (u) { return norm(u) === norm(v); })[0];   // "Maths" from an exam shows as "Mathematics"
          list.push(plain || v);
        });
        fillOptions(rf.subject, list, "All subjects", rf.subject.value);
        regChapters();
      };
      rf.board.addEventListener("change", regSubjects);
      rf.class_level.addEventListener("change", regSubjects);
      rf.subject.addEventListener("change", regChapters);
      if (window.fetch) fetch("exam.php?list=1", { cache: "no-store", headers: { "Accept": "application/json" } })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (data) { regExams = (data && data.exams) || []; regSubjects(); })
        .catch(function () {});
    }

    // My account → My class & subjects: the chapter list follows the subject ("All subjects": all chapters).
    var myClass = document.querySelector("form[data-my-class]");
    if (myClass) {
      var mySubject = myClass.querySelector("[data-my-subject]");
      var myChapter = myClass.querySelector("[data-my-chapter]");
      var myChapters = {};
      try { myChapters = JSON.parse(myClass.getAttribute("data-chapters") || "{}") || {}; } catch (err) { myChapters = {}; }
      mySubject.addEventListener("change", function () {
        var list = [];
        Object.keys(myChapters).forEach(function (k) { if (mySubject.value && norm(k) === norm(mySubject.value)) list = myChapters[k] || []; });
        fillOptions(myChapter, list, "All chapters", "");
        myChapter.disabled = !mySubject.value;
      });
    }

    // Exams page: the open exams (written in the website admin). A signed-in student gets only the exams of
    // their board and class (as they registered them: the server leaves out the others) and picks one subject
    // and one chapter, or all of them; the choice is kept with their account.
    var list = document.querySelector("[data-exam-list]");
    if (list) {
      var empty = document.querySelector("[data-exam-empty]");
      var choice = document.querySelector("[data-exam-choice]");
      var showEmpty = function () { list.classList.remove("is-loading"); list.innerHTML = ""; if (empty) empty.hidden = false; };
      var card = function (e) {
        var c = el("div", "card exam");
        var tags = el("div");
        if (e.board) tags.appendChild(el("span", "tag tag-green", e.board));
        if (e.class_level) tags.appendChild(el("span", "tag tag-orange", /^\d+$/.test(e.class_level) ? "Class " + e.class_level : e.class_level));
        if (e.subject) tags.appendChild(el("span", "tag", e.subject));
        c.appendChild(tags);
        c.appendChild(el("h3", "", e.title));
        if (e.chapter) c.appendChild(el("p", "small muted exam-chapter", "Chapter: " + e.chapter));
        var meta = el("div", "meta");
        meta.appendChild(el("span", "", "⏱️ " + e.duration + " min"));
        meta.appendChild(el("span", "", "❓ " + e.questions + " questions"));
        if (e.marks) meta.appendChild(el("span", "", "🏅 " + e.marks + " marks"));
        meta.appendChild(el("span", e.fee > 0 ? "exam-fee" : "", e.fee > 0 ? "💳 " + e.fee_text : "Free"));
        c.appendChild(meta);
        if (e.description) c.appendChild(el("p", "muted", e.description.length > 160 ? e.description.slice(0, 157) + "…" : e.description));
        var a = el("a", "btn btn-primary btn-sm", "Take this exam");
        a.href = e.url;
        c.appendChild(a);
        return c;
      };
      var show = function (exams) {
        if (!exams.length) { showEmpty(); return; }
        if (empty) empty.hidden = true;
        list.classList.remove("is-loading");
        list.innerHTML = "";
        exams.forEach(function (e) { list.appendChild(card(e)); });
      };
      if (!window.fetch) showEmpty();
      else fetch("exam.php?list=1", { cache: "no-store", headers: { "Accept": "application/json" } })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (data) {
          var exams = (data && data.exams) || [];
          var me = data && data.me;
          var hint = document.querySelector("[data-exam-signin]");
          if (hint) hint.hidden = !!me;                         // shown from the start, so the page does not jump
          if (!me || !choice) {
            show(exams);
            return;
          }
          choice.hidden = false;
          var f = choice.elements;
          var forText = choice.querySelector("[data-choice-class]");
          if (forText) forText.textContent = me["for"] || "every class (add your board and class on your account page)";
          var saveTimer = null;
          var save = function () {
            var body = new FormData();
            body.set("action", "choose");
            body.set("csrf", me.csrf);
            body.set("subject", f.subject.value);
            body.set("chapter", f.chapter.disabled ? "" : f.chapter.value);
            fetch("exam.php", { method: "POST", body: body, credentials: "same-origin" }).catch(function () {});
          };
          var pick = choice.querySelector("[data-choice-pick]");
          var pickSubjects = choice.querySelector("[data-pick-subjects]");
          var pickChapters = choice.querySelector("[data-pick-chapters]");
          var chip = function (box, field, value, label, count, active) {
            var b = el("button", "btn btn-light btn-sm pick-btn" + (active ? " is-active" : ""), label + " (" + count + ")");
            b.type = "button";
            b.setAttribute("data-pick", value);
            b.setAttribute("data-pick-field", field);
            b.setAttribute("aria-pressed", active ? "true" : "false");
            box.appendChild(b);
          };
          // One subject and one chapter, or "All subjects" / "All chapters": the lists, the quick buttons and the exams.
          var render = function (keepSubject, keepChapter) {
            var subjects = uniq(exams.map(function (e) { return e.subject; }));
            fillOptions(f.subject, subjects, "All subjects", keepSubject);
            var subject = f.subject.value;
            var bySubject = exams.filter(function (e) { return same(e.subject, subject); });
            var chapters = subject ? uniq(bySubject.map(function (e) { return e.chapter; })) : [];
            fillOptions(f.chapter, chapters, "All chapters", subject ? keepChapter : "");
            f.chapter.disabled = !subject;
            var chapter = f.chapter.disabled ? "" : f.chapter.value;
            var shown = bySubject.filter(function (e) { return same(e.chapter, chapter); });
            if (pick) {
              pickSubjects.innerHTML = "";
              pickChapters.innerHTML = "";
              if (subjects.length > 1) {
                chip(pickSubjects, "subject", "", "All subjects", exams.length, !subject);
                subjects.forEach(function (v) { chip(pickSubjects, "subject", v, v, exams.filter(function (e) { return same(e.subject, v); }).length, !!subject && norm(v) === norm(subject)); });
              }
              if (subject && chapters.length > 1) {
                chip(pickChapters, "chapter", "", "All chapters", bySubject.length, !chapter);
                chapters.forEach(function (v) { chip(pickChapters, "chapter", v, v, bySubject.filter(function (e) { return same(e.chapter, v); }).length, !!chapter && norm(v) === norm(chapter)); });
              }
              pickSubjects.hidden = !pickSubjects.children.length;
              pickChapters.hidden = !pickChapters.children.length;
              pick.hidden = pickSubjects.hidden && pickChapters.hidden;
            }
            var sum = choice.querySelector("[data-choice-sum]");
            if (sum) sum.textContent = shown.length + (shown.length === 1 ? " exam" : " exams") + " for you" +
              (subject ? " in " + subject + (chapter ? " – " + chapter : " (all chapters)") : " (all subjects)");
            if (empty) empty.textContent = !exams.length ? "No exams for your class are open right now. New exams are added regularly – please check again soon."
              : "No exam for this choice yet. New exams are added regularly – please check again soon, or choose " + (chapter ? "All chapters." : "All subjects.");
            show(shown);
          };
          render(me.subject, me.chapter);
          var changedChoice = function (target) {
            if (target === f.subject) render(f.subject.value, "");
            else render(f.subject.value, f.chapter.value);
            clearTimeout(saveTimer);
            saveTimer = setTimeout(save, 400);
          };
          choice.addEventListener("change", function (e) { changedChoice(e.target); });
          choice.addEventListener("click", function (e) {
            var b = e.target.closest && e.target.closest("[data-pick]");
            if (!b) return;
            var target = f[b.getAttribute("data-pick-field")];
            target.value = b.getAttribute("data-pick");
            changedChoice(target);
            var again = choice.querySelector('[data-pick-field="' + b.getAttribute("data-pick-field") + '"].is-active');
            if (again) again.focus();
          });
          choice.addEventListener("submit", function (e) { e.preventDefault(); save(); });
        })
        .catch(showEmpty);
    }

    // Taking an exam: the timer, the answered count, saving answers as the student goes,
    // and sending the exam by itself when the time is up.
    var examForm = document.querySelector("form[data-exam-form]");
    if (examForm) {
      var timer = document.querySelector("[data-seconds-left]");
      var answeredEl = document.querySelector("[data-answered]");
      var note = examForm.querySelector("[data-unanswered-note]");
      // One question at a time (data-one): only the question the student is on is in the page.
      var one = examForm.getAttribute("data-one") === "1";
      var stepBox = examForm.querySelector("[data-step-box]");
      var names = {}, total = 0, before = 0;
      var findNames = function () {
        names = {};
        Array.prototype.forEach.call(examForm.elements, function (f) {
          if (/^q\[/.test(f.name)) names[f.name] = true;
        });
        if (one) {
          var q = stepBox.querySelector("[data-step-q]");
          before = q ? parseInt(q.getAttribute("data-before"), 10) || 0 : 0;
        }
      };
      findNames();
      total = one ? parseInt(examForm.getAttribute("data-count"), 10) || 0 : Object.keys(names).length;
      var submitting = false, dirty = false, saveTimer = null, stepping = false;

      // How long each question takes (all questions on one page; one at a time is timed by the server):
      // the seconds on the question being answered, or else the one in view, only while the exam is on the
      // screen. They go to the server with the answers (it never takes more seconds than have passed).
      var qtInput = one ? null : examForm.querySelector("[data-qt]");
      var qtPending = {}, qtLast = null, qtTouched = null;
      var qtTake = function (keep) {                 // the whole seconds not sent yet ({question id: seconds}, or null)
        var out = null;
        Object.keys(qtPending).forEach(function (id) {
          var s = Math.floor(qtPending[id]);
          if (s >= 1) {
            out = out || {};
            out[id] = s;
            if (!keep) qtPending[id] -= s;
          }
        });
        return out;
      };
      var qtGiveBack = function (sent) {             // not saved: sent again next time
        if (sent) Object.keys(sent).forEach(function (id) { qtPending[id] = (qtPending[id] || 0) + sent[id]; });
      };
      var qtWaiting = function () {
        var n = 0;
        Object.keys(qtPending).forEach(function (id) { n += qtPending[id]; });
        return n;
      };
      if (qtInput) {
        ["focusin", "click", "input", "change"].forEach(function (type) {
          examForm.addEventListener(type, function (e) {
            var card = e.target && e.target.closest ? e.target.closest("[data-qid]") : null;
            if (card) qtTouched = card;
          });
        });
        var qtCards = examForm.querySelectorAll("[data-qid]");
        var qtOnScreen = function () {
          var bar = document.querySelector(".exam-bar");
          var top = bar ? Math.max(0, bar.getBoundingClientRect().bottom) : 0, bottom = window.innerHeight;
          if (qtTouched) {
            var t = qtTouched.getBoundingClientRect();
            if (t.bottom > top + 40 && t.top < bottom - 40) return qtTouched;   // the question being answered, while in view
          }
          var line = top + (bottom - top) * 0.35, best = null, far = Infinity;
          for (var i = 0; i < qtCards.length; i++) {
            var r = qtCards[i].getBoundingClientRect();
            var d = r.top <= line && r.bottom >= line ? 0 : Math.min(Math.abs(r.top - line), Math.abs(r.bottom - line));
            if (d < far) { far = d; best = qtCards[i]; }
          }
          return best;
        };
        setInterval(function () {
          var now = Date.now(), gap = qtLast === null ? 0 : now - qtLast;
          qtLast = now;
          if (gap <= 0 || gap > 5000 || submitting || document.hidden || document.body.classList.contains("exam-away")) return;
          var card = qtOnScreen();
          if (!card) return;
          var id = card.getAttribute("data-qid");
          qtPending[id] = (qtPending[id] || 0) + gap / 1000;
        }, 1000);
      }
      var countAnswered = function () {
        var n = 0;
        Object.keys(names).forEach(function (name) {
          var fields = examForm.querySelectorAll('[name="' + name.replace(/"/g, '\\"') + '"]');
          for (var i = 0; i < fields.length; i++) {
            var f = fields[i];
            if (f.type === "radio" ? f.checked : f.value.trim() !== "") { n++; break; }
          }
        });
        var current = n;
        if (one) n += before;
        if (answeredEl) answeredEl.textContent = n;
        if (note) note.textContent = n === total ? "You have answered every question." :
          "You have answered " + n + " of " + total + " questions.";
        if (one) {
          var saveBtn = examForm.querySelector('[data-step="save"]');
          if (saveBtn) saveBtn.disabled = current === 0;      // "Save & next" once the question is answered; "Skip" otherwise
        }
        return n;
      };
      // The form's answers; a question with no answer is sent empty, so a cleared answer is cleared on the server too.
      var formData = function () {
        var data = new FormData(examForm);
        Object.keys(names).forEach(function (name) { if (!data.has(name)) data.set(name, ""); });
        return data;
      };
      // minSeconds: also sent with no new answer once the page has counted this many seconds on the questions.
      var save = function (minSeconds) {
        clearTimeout(saveTimer);
        if ((!dirty && !(qtInput && minSeconds && qtWaiting() >= minSeconds)) || submitting || stepping || !window.fetch) return;
        dirty = false;
        var data = formData();
        data.set("action", "save");
        var sent = qtInput ? qtTake() : null;
        if (sent) data.set("qt", JSON.stringify(sent));
        fetch("exam.php", { method: "POST", body: data, credentials: "same-origin" })
          .then(function (r) { if (!r.ok && r.status !== 409) { dirty = true; qtGiveBack(sent); } })
          .catch(function () { dirty = true; qtGiveBack(sent); });
      };
      var changed = function () {
        countAnswered();
        dirty = true;
        clearTimeout(saveTimer);
        saveTimer = setTimeout(save, 1500);
      };
      examForm.addEventListener("change", changed);
      examForm.addEventListener("input", function (e) { if (e.target.type !== "radio") changed(); });
      examForm.addEventListener("click", function (e) {
        var b = e.target.closest && e.target.closest("[data-clear]");
        if (!b) return;
        b.closest("fieldset").querySelectorAll("input[type=radio]").forEach(function (r) { r.checked = false; });
        changed();
      });

      // "Save & next" / "Skip": the next question comes from the server without leaving the page
      // (a full-screen exam stays in full screen). Without JavaScript the buttons send the form.
      if (one && stepBox && window.fetch) {
        var step = function (go) {
          if (stepping || submitting) return;
          stepping = true;
          clearTimeout(saveTimer);
          dirty = false;
          var data = formData();
          data.set("action", "step");
          data.set("ajax", "1");
          data.set("go", go);
          examForm.querySelectorAll("[data-step]").forEach(function (b) { b.disabled = true; });
          var stepNote = stepBox.querySelector("[data-step-note]");
          fetch("exam.php", { method: "POST", body: data, credentials: "same-origin", headers: { "Accept": "application/json" } })
            .then(function (r) { return r.json(); })
            .then(function (d) {
              stepping = false;
              if (!d || !d.ok) throw new Error("not saved");
              if (d.finished) { submitting = true; window.location.href = d.result; return; }
              stepBox.innerHTML = d.html;
              findNames();
              countAnswered();
              var first = stepBox.querySelector("input:not([type=hidden]), button[type=submit]");
              var bar = document.querySelector(".exam-bar");
              window.scrollTo(0, Math.max(0, stepBox.getBoundingClientRect().top + window.pageYOffset - (bar ? bar.offsetHeight : 0) - 16));
              if (first && first.type !== "radio") first.focus({ preventScroll: true });
            })
            .catch(function () {
              stepping = false;
              countAnswered();
              examForm.querySelectorAll('[data-step="skip"], [data-step="back"]').forEach(function (b) { b.disabled = false; });
              if (stepNote) stepNote.textContent = "This could not reach the server. Please check your internet and press the button again.";
            });
        };
        examForm.addEventListener("click", function (e) {
          var b = e.target.closest && e.target.closest("[data-step]");
          if (!b) return;
          e.preventDefault();
          if (!b.disabled) step(b.getAttribute("data-step"));
        });
        examForm.addEventListener("keydown", function (e) {      // Enter in a typed answer: Save & next (not Submit exam)
          if (e.key !== "Enter" || !e.target.name || !/^q\[/.test(e.target.name)) return;
          e.preventDefault();
          var b = examForm.querySelector('[data-step="save"]');
          if (b && !b.disabled) step("save");
        });
      }
      setInterval(function () { save(30); }, 20000);
      document.addEventListener("visibilitychange", function () { if (document.hidden) save(1); });
      countAnswered();

      // "Submit exam" / "Finish exam": asked on the page itself (a browser dialog would leave full screen).
      var ask = document.querySelector("[data-exam-ask]");
      var qtFinal = function () {                     // the seconds not sent yet go with the finished exam
        if (!qtInput) return;
        var all = qtTake(true);
        qtInput.value = all ? JSON.stringify(all) : "";
      };
      var sendNow = function () {
        qtFinal();
        submitting = true;
        if (ask) ask.hidden = true;
        examForm.submit();
      };
      examForm.addEventListener("submit", function (e) {
        if (submitting || (e.submitter && e.submitter.hasAttribute("data-step"))) return;   // Save & next / Skip without fetch: sent as they are
        var left = total - countAnswered();
        var question = (left > 0 ? left + (left === 1 ? " question is" : " questions are") + " not answered. " : "") +
          "Submit your answers now? You cannot change them afterwards.";
        e.preventDefault();
        if (!ask) { if (window.confirm(question)) sendNow(); return; }
        ask.querySelector("[data-ask-text]").textContent = question;
        ask.hidden = false;
        ask.querySelector("[data-ask-no]").focus();
      });
      if (ask) {
        ask.querySelector("[data-ask-yes]").addEventListener("click", sendNow);
        ask.querySelector("[data-ask-no]").addEventListener("click", function () { ask.hidden = true; });
      }
      window.addEventListener("beforeunload", function () { save(1); });

      // No going back until the exam is sent ("Finish exam", or the time is up): the Back button,
      // the back gesture, Alt+Left, Backspace and the mouse's back button keep the student on the exam,
      // and leaving the page any other way asks first.
      var toastEl = null, toastTimer = null;
      var toast = function (text) {
        if (!toastEl) {
          toastEl = document.createElement("div");
          toastEl.className = "exam-toast";
          toastEl.setAttribute("role", "status");
          document.body.appendChild(toastEl);
        }
        toastEl.textContent = text;
        toastEl.hidden = false;
        clearTimeout(toastTimer);
        toastTimer = setTimeout(function () { toastEl.hidden = true; }, 4000);
      };
      var noBack = "The Back button is turned off during the exam. Press \u201cFinish exam\u201d when you are done.";
      var guard = function () {
        if (submitting || !window.history || !history.pushState) return;
        if (!(history.state && history.state.examGuard)) history.pushState({ examGuard: 1 }, "", window.location.href);
      };
      guard();
      // A step added while the student taps or types is one the browser keeps (some skip steps added without one).
      document.addEventListener("pointerdown", guard, true);
      document.addEventListener("keydown", guard, true);
      window.addEventListener("popstate", function () {
        if (submitting) return;
        guard();
        toast(noBack);
      });
      var typing = function (el) {
        if (!el) return false;
        if (el.isContentEditable || el.tagName === "TEXTAREA") return true;
        return el.tagName === "INPUT" && !/^(radio|checkbox|button|submit|reset|hidden|file|image|range|color)$/i.test(el.type);
      };
      document.addEventListener("keydown", function (e) {
        if (submitting) return;
        var k = (e.key || "").toLowerCase();
        var back = k === "browserback" || k === "browserforward" || (e.altKey && (k === "arrowleft" || k === "arrowright")) ||
                   ((e.metaKey) && (k === "[" || k === "]")) || (k === "backspace" && !typing(e.target));
        var reload = k === "f5" || k === "browserrefresh" || ((e.ctrlKey || e.metaKey) && k === "r");
        if (back || reload) {
          e.preventDefault();
          if (back) toast(noBack);
        }
      });
      ["mouseup", "pointerup", "auxclick"].forEach(function (type) {   // the mouse's own back and forward buttons
        window.addEventListener(type, function (e) {
          if (!submitting && (e.button === 3 || e.button === 4)) { e.preventDefault(); if (type === "mouseup") toast(noBack); }
        }, true);
      });
      window.addEventListener("beforeunload", function (e) {
        if (!submitting) { e.preventDefault(); e.returnValue = ""; }
      });

      // Full-screen exam: the questions show only in full screen. Leaving full screen, the tab
      // or the window is reported (the server counts it and sends the exam at the limit).
      if (examForm.getAttribute("data-lock") === "1") {
        var root = document.documentElement, body = document.body;
        var lockScreen = document.querySelector("[data-lock-screen]");
        var goBtn = lockScreen.querySelector("[data-lock-go]");
        var warnEl = lockScreen.querySelector("[data-lock-warn]");
        var titleEl = lockScreen.querySelector("[data-lock-title]");
        var noteEl = lockScreen.querySelector("[data-lock-note]");
        var started = examForm.getAttribute("data-lock-in") === "1";
        var leaves = parseInt(examForm.getAttribute("data-leaves"), 10) || 0;
        var limit = parseInt(examForm.getAttribute("data-lock-limit"), 10) || 0;
        var away = true, unloading = false;
        var fullOn = document.fullscreenEnabled;
        if (fullOn === undefined) fullOn = document.webkitFullscreenEnabled;
        // iPhones only show videos in full screen: there the exam counts leaving the page or the browser.
        var canFull = !!(root.requestFullscreen || root.webkitRequestFullscreen) && fullOn !== false &&
                      !/iPhone|iPod/.test(navigator.userAgent || "");
        var fullEl = function () { return document.fullscreenElement || document.webkitFullscreenElement || null; };
        var active = function () { return !away && !submitting && !unloading; };
        if (!canFull) {
          noteEl.textContent = "This device cannot lock the screen. Leaving this page or the browser still counts.";
          goBtn.textContent = started ? "Back to the exam" : "Start the exam";
        }
        var report = function (event, why) {
          if (!window.fetch) return;
          var data = new FormData(examForm);
          data.set("action", "lock");
          data.set("event", event);
          if (why) data.set("why", why);
          var sent = qtInput ? qtTake() : null;
          data.delete("qt");
          if (sent) data.set("qt", JSON.stringify(sent));
          fetch("exam.php", { method: "POST", body: data, credentials: "same-origin", keepalive: true })
            .then(function (r) { if (!r.ok) throw new Error("not saved"); return r.json(); })
            .then(function (d) {
              if (!d || !d.ok) { qtGiveBack(sent); return; }
              leaves = d.leaves;
              if (d.finished) {
                submitting = true;
                window.location.href = d.result;
              } else if (away) {
                showWarning();
              }
            })
            .catch(function () { qtGiveBack(sent); });
        };
        var showWarning = function () {
          if (!leaves) { warnEl.hidden = true; return; }
          warnEl.hidden = false;
          warnEl.textContent = "You have left the exam " + leaves + (leaves === 1 ? " time" : " times") +
            (limit ? " of " + limit + "." + (limit - leaves === 1 ? " If you leave once more, your exam is sent by itself." :
                                              " At " + limit + ", your exam is sent by itself.") : ".");
        };
        var begin = function () {
          if (submitting) return;
          away = false;
          body.classList.remove("exam-away");
          if (navigator.keyboard && navigator.keyboard.lock) navigator.keyboard.lock().catch(function () {});
          report("in");
          started = true;
          guard();
        };
        var leave = function (why) {
          if (!active()) return;
          away = true;
          body.classList.add("exam-away");
          titleEl.textContent = "You left the exam";
          goBtn.textContent = canFull ? "Back to the exam in full screen" : "Back to the exam";
          leaves++;
          showWarning();
          report("left", why);
          save();
        };
        goBtn.addEventListener("click", function () {
          if (!canFull) { begin(); return; }
          var asked = root.requestFullscreen ? root.requestFullscreen({ navigationUI: "hide" }) : root.webkitRequestFullscreen();
          if (asked && asked.then) {
            asked.then(function () { if (fullEl()) begin(); }).catch(function () {
              noteEl.textContent = "Full screen did not open. Please try again, or use another browser (Chrome, Edge, Firefox).";
            });
          } else {
            setTimeout(function () {
              if (fullEl()) begin();
              else noteEl.textContent = "Full screen did not open. Please try again, or use another browser (Chrome, Edge, Firefox).";
            }, 400);
          }
        });
        var onFull = function () { if (canFull && !fullEl()) leave("fs"); };
        document.addEventListener("fullscreenchange", onFull);
        document.addEventListener("webkitfullscreenchange", onFull);
        document.addEventListener("visibilitychange", function () { if (document.hidden) leave("tab"); });
        window.addEventListener("blur", function () {
          setTimeout(function () { if (!document.hasFocus() && !document.hidden) leave("win"); }, 400);
        });
        window.addEventListener("pagehide", function () { unloading = true; });
        window.addEventListener("pageshow", function (e) { if (e.persisted) window.location.reload(); });
        // No copying, pasting, right-click, printing or developer tools while the exam runs.
        ["copy", "cut", "paste", "contextmenu", "dragstart"].forEach(function (type) {
          document.addEventListener(type, function (e) { if (!submitting) e.preventDefault(); });
        });
        document.addEventListener("keydown", function (e) {
          if (submitting) return;
          var k = (e.key || "").toLowerCase();
          if (k === "f12" || ((e.ctrlKey || e.metaKey) && ["c", "x", "v", "p", "s", "u"].indexOf(k) !== -1) ||
              ((e.ctrlKey || e.metaKey) && e.shiftKey && ["i", "j", "c"].indexOf(k) !== -1)) e.preventDefault();
        });
        showWarning();
      }

      if (timer) {
        var end = Date.now() + parseInt(timer.getAttribute("data-seconds-left"), 10) * 1000;
        var tick = function () {
          var s = Math.max(0, Math.round((end - Date.now()) / 1000));
          var h = Math.floor(s / 3600), m = Math.floor((s % 3600) / 60), sec = s % 60;
          var two = function (n) { return (n < 10 ? "0" : "") + n; };
          timer.textContent = (h ? h + ":" : "") + two(m) + ":" + two(sec);
          timer.classList.toggle("is-low", s <= 60);
          if (s === 60) timer.setAttribute("aria-live", "polite");
          if (s <= 0 && !submitting) {
            qtFinal();
            submitting = true;
            timer.textContent = "Time is up";
            examForm.submit();
            return;
          }
          if (s > 0) setTimeout(tick, 250);
        };
        tick();
      }
    }

    // Contact details: elements are hidden when the value is empty.
    var phoneDigits = (SITE.phone || "").replace(/[^\d+]/g, "");
    var values = {
      email: SITE.email ? { text: SITE.email, href: "mailto:" + SITE.email } : null,
      phone: SITE.phone ? { text: SITE.phone, href: "tel:" + phoneDigits } : null,
      whatsapp: SITE.whatsapp ? { text: "Chat on WhatsApp", href: "https://wa.me/" + SITE.whatsapp.replace(/\D/g, "") } : null
    };
    Object.keys(values).forEach(function (key) {
      var v = values[key];
      document.querySelectorAll('[data-contact="' + key + '"]').forEach(function (el) {
        if (!v) { el.hidden = true; return; }
        var link = el.matches("a") ? el : el.querySelector("a");
        if (link) {
          link.href = v.href;
          if (!link.hasAttribute("data-keep-text")) link.textContent = v.text;
        }
      });
    });
    // The developer's name and phone ("Website developed by …"): hidden when there is no name.
    var devName = (SITE.developer || "").trim(), devPhone = (SITE.developer_phone || "").trim();
    document.querySelectorAll("[data-developer]").forEach(function (el) {
      if (!devName) { el.hidden = true; return; }
      var name = el.querySelector("[data-developer-name]"), phone = el.querySelector("[data-developer-phone]");
      if (name) name.textContent = devName;
      if (phone) {
        if (devPhone) { phone.textContent = devPhone; phone.href = "tel:" + devPhone.replace(/[^\d+]/g, ""); }
        var wrap = phone.closest("[data-developer-phone-wrap]") || phone;
        wrap.hidden = !devPhone;
      }
      el.hidden = false;
    });

    // A new certificate: the AI is writing its wording; reload when it is ready (for up to two minutes).
    var wait = document.querySelector("[data-cert-wait]");
    if (wait && window.fetch) {
      var tries = 0, code = wait.getAttribute("data-cert-wait");
      var ask = function () {
        tries += 1;
        fetch("certificate.php?ready=1&code=" + encodeURIComponent(code), { cache: "no-store", credentials: "same-origin" })
          .then(function (r) { return r.json(); })
          .then(function (d) { if (d && d.ready) { location.reload(); } else if (tries < 60) { setTimeout(ask, 2000); } else { wait.hidden = true; } })
          .catch(function () { if (tries < 60) setTimeout(ask, 3000); });
      };
      setTimeout(ask, 1500);
    }

    // The AI's feedback on an exam result: shown as soon as it is written (for up to two minutes).
    var fbWait = document.querySelector("[data-feedback-wait]");
    if (fbWait && window.fetch) {
      var fbTries = 0, fbId = fbWait.getAttribute("data-feedback-wait"), fbText = fbWait.querySelector("[data-feedback-text]");
      var fbAsk = function () {
        fbTries += 1;
        fetch("exam.php?feedback=" + encodeURIComponent(fbId), { cache: "no-store", credentials: "same-origin" })
          .then(function (r) { return r.json(); })
          .then(function (d) {
            if (d && d.ready) { fbText.textContent = d.body; fbWait.removeAttribute("data-feedback-wait"); }
            else if (d && d.waiting && fbTries < 40) { setTimeout(fbAsk, 3000); }
            else { fbWait.hidden = true; }
          })
          .catch(function () { if (fbTries < 40) { setTimeout(fbAsk, 4000); } else { fbWait.hidden = true; } });
      };
      setTimeout(fbAsk, 2500);
    }

    var anyContact = SITE.email || SITE.phone || SITE.whatsapp;
    document.querySelectorAll("[data-if-no-contact]").forEach(function (el) { el.hidden = !!anyContact; });
    document.querySelectorAll("[data-if-contact]").forEach(function (el) { el.hidden = !anyContact; });

    // Admin picture uploads (Home page sliders, shop and course covers): a big photo is made smaller on this device
    // before it is sent (data-shrink: its longest side in pixels), so a 6 MB phone photo goes up as a few hundred KB.
    document.querySelectorAll("input[type=file][data-shrink]").forEach(function (input) {
      var form = input.form, job = null;
      var note = document.createElement("span");
      note.className = "shrink-note";
      note.setAttribute("aria-live", "polite");
      note.hidden = true;
      input.parentNode.insertBefore(note, input.nextSibling);
      function size(n) { return n >= 1048576 ? (n / 1048576).toFixed(1) + " MB" : Math.max(1, Math.round(n / 1024)) + " KB"; }
      input.addEventListener("change", function () {
        var file = input.files && input.files[0];
        note.hidden = !file;
        job = null;
        if (!file) return;
        if (!/^image\/(jpeg|png|webp)$/.test(file.type) || !window.DataTransfer || !window.File || !window.URL || !URL.createObjectURL) {
          note.textContent = "Ready: " + size(file.size) + ".";
          return;
        }
        note.textContent = "Making the picture smaller for a fast upload…";
        var mine = job = shrinkPicture(file, parseInt(input.getAttribute("data-shrink"), 10) || 1600).then(function (small) {
          if (!input.files || input.files[0] !== file) return;         // another picture was picked meanwhile
          if (small && small.size < file.size) {
            var dt = new DataTransfer();
            dt.items.add(small);
            input.files = dt.files;
            note.textContent = "Ready: made smaller from " + size(file.size) + " to " + size(small.size) + ", so it uploads fast.";
          } else note.textContent = "Ready: " + size(file.size) + ".";
        }, function () {
          note.textContent = "Ready: " + size(file.size) + ".";
        }).then(function () { if (job === mine) job = null; });
      });
      if (form) form.addEventListener("submit", function (e) {
        if (!job || e.defaultPrevented) return;               // (the shop's own upload sends this form when its file is in)
        e.preventDefault();                                   // the smaller copy is nearly ready: send it, not the big one
        var button = e.submitter;
        job.then(function () {
          if (form.requestSubmit) form.requestSubmit(button && button.form === form ? button : undefined);
          else form.submit();
        });
      });
    });

    // Admin pages: ask before deleting.
    document.querySelectorAll("form[data-confirm]").forEach(function (form) {
      form.addEventListener("submit", function (e) {
        if (!window.confirm(form.getAttribute("data-confirm"))) e.preventDefault();
      });
    });
    // Notice bar (Settings in the website admin)
    if (SITE.notice && !document.body.classList.contains("admin")) {
      var bar = document.createElement("div");
      bar.className = "site-notice";
      bar.setAttribute("role", "status");
      bar.textContent = SITE.notice;
      document.body.insertBefore(bar, document.body.firstChild);
    }

    // Year in the footer
    document.querySelectorAll("[data-year]").forEach(function (el) { el.textContent = new Date().getFullYear(); });

    // "Print / Save as PDF" buttons (the certificate page)
    if (document.body.hasAttribute("data-print-auto")) setTimeout(function () { window.print(); }, 600);   // "⬇ PDF": the print window opens by itself
    document.querySelectorAll("[data-print]").forEach(function (b) {
      b.addEventListener("click", function () { window.print(); });
    });

    // Admin → Teachers: picking a role ticks that role's parts (they can still be changed one by one).
    document.querySelectorAll("[data-role-select]").forEach(function (sel) {
      sel.addEventListener("change", function () {
        var form = sel.closest("form"), opt = sel.options[sel.selectedIndex];
        var perms = (opt && opt.getAttribute("data-perms") || "").split(",");
        if (!form) return;
        form.querySelectorAll("[data-perm]").forEach(function (box) {
          box.checked = perms.indexOf(box.getAttribute("data-perm")) !== -1;
        });
      });
    });

    // Log in page: Student / Parent tabs (without JavaScript both forms show). #parent opens the parent's.
    document.querySelectorAll("[data-tabs]").forEach(function (box) {
      var tabs = box.querySelectorAll("[data-tab]"), panels = box.querySelectorAll("[data-panel]");
      function show(name, focus) {
        tabs.forEach(function (t) {
          var on = t.getAttribute("data-tab") === name;
          t.setAttribute("aria-selected", on ? "true" : "false");
          t.tabIndex = on ? 0 : -1;
          if (on && focus) t.focus();
        });
        panels.forEach(function (p) { p.hidden = p.getAttribute("data-panel") !== name; });
      }
      tabs.forEach(function (t, i) {
        t.addEventListener("click", function () { show(t.getAttribute("data-tab")); history.replaceState(null, "", "#" + t.getAttribute("data-tab")); });
        t.addEventListener("keydown", function (e) {
          if (e.key !== "ArrowRight" && e.key !== "ArrowLeft") return;
          var n = tabs[(i + (e.key === "ArrowRight" ? 1 : tabs.length - 1)) % tabs.length];
          show(n.getAttribute("data-tab"), true);
        });
      });
      var want = location.hash.replace("#", "");
      show(box.querySelector('[data-tab="' + want + '"]') ? want : tabs[0].getAttribute("data-tab"));
    });

    // Admin → an exam's settings: "Use saved instructions" fills in the instructions box.
    document.querySelectorAll("select[data-fill]").forEach(function (sel) {
      sel.addEventListener("change", function () {
        var box = document.getElementById(sel.getAttribute("data-fill"));
        if (box && sel.value) { box.value = sel.value; box.focus(); }
        sel.selectedIndex = 0;
      });
    });

    // Admin → Reset password: typing a password picks "I type the password".
    document.querySelectorAll("form[data-reset-form]").forEach(function (form) {
      var typed = form.querySelector("input[name=password]"), radio = form.querySelector("input[name=how][value=type]");
      if (typed && radio) typed.addEventListener("input", function () { if (typed.value) radio.checked = true; });
    });

    // Admin side menu: on a phone it opens as a panel; a link closes it.
    document.querySelectorAll(".admin-side a").forEach(function (a) {
      a.addEventListener("click", function () {
        var side = document.getElementById("nav-links"), t = document.querySelector(".menu-toggle");
        if (side && side.classList.contains("open")) { side.classList.remove("open"); if (t) t.setAttribute("aria-expanded", "false"); }
      });
    });

    // My account → Messages from teachers: opening one marks it read.
    document.querySelectorAll("[data-inbox-id]").forEach(function (item) {
      item.addEventListener("toggle", function () {
        if (!item.open || !item.classList.contains("is-unread")) return;
        var form = item.querySelector("form");
        if (!form || !window.fetch) return;
        var data = new FormData(form);
        data.set("action", "inbox_read");
        data.delete("reply");
        item.classList.remove("is-unread");
        fetch(form.getAttribute("action"), { method: "POST", body: data, credentials: "same-origin" }).catch(function () {});
      });
    });

    // Admin → Message students: show only the choice for who gets it (a class, a group or one student).
    document.querySelectorAll("[data-inbox-form]").forEach(function (form) {
      function show() {
        var picked = form.querySelector("input[name=to_kind]:checked");
        var kind = picked ? picked.value : "all";
        form.querySelectorAll("[data-to]").forEach(function (block) {
          var on = block.getAttribute("data-to") === kind;
          block.hidden = !on;
          block.querySelectorAll("input, select").forEach(function (f) { f.disabled = !on; });
        });
      }
      form.querySelectorAll("input[name=to_kind]").forEach(function (r) { r.addEventListener("change", show); });
      show();
    });

    // Slow actions (the AI writing a certificate): the clicked button or link says it is working.
    function busy(el) {
      if (el && el.hasAttribute("data-busy")) {
        el.textContent = el.getAttribute("data-busy");
        el.setAttribute("aria-busy", "true");
        el.classList.add("is-busy");
      }
    }
    document.addEventListener("submit", function (e) {
      var button = e.submitter;
      setTimeout(function () { if (!e.defaultPrevented) { busy(button); } }, 0);
    });
    document.addEventListener("click", function (e) {
      var link = e.target.closest && e.target.closest("a[data-busy]");
      if (link && !e.ctrlKey && !e.metaKey && !e.shiftKey && e.button === 0) { busy(link); }
    });

    // Mobile menu
    var toggle = document.querySelector(".menu-toggle");
    var links = document.getElementById("nav-links");
    if (toggle && links) {
      toggle.addEventListener("click", function () {
        var open = links.classList.toggle("open");
        toggle.setAttribute("aria-expanded", open ? "true" : "false");
      });
    }

    // Admin, Settings → AI → Other AI service: the address box shows only for "Another service (its address)".
    document.querySelectorAll("select[data-ai-url-toggle]").forEach(function (sel) {
      var box = sel.form && sel.form.querySelector("[data-ai-url]");
      if (!box) return;
      sel.addEventListener("change", function () {
        box.hidden = sel.value !== "url";
        box.querySelector("input[type=url]").required = sel.value === "url";
      });
    });

    // Shop: choosing a class shows that class at once.
    document.querySelectorAll("select[data-autosubmit]").forEach(function (sel) {
      sel.addEventListener("change", function () {
        if (!sel.form) return;
        if (sel.form.requestSubmit) sel.form.requestSubmit(); else sel.form.submit();
      });
    });

    // Forms sent by PHP (contact.php, register.php): the answer is shown under the form
    // (register.php then opens the exams page).
    // Where PHP is not available, the contact form opens the visitor's email app (or WhatsApp).
    document.querySelectorAll("#contact-form, form[data-ajax-form]").forEach(function (form) {
      var status = form.querySelector("[data-form-status]") || document.getElementById("form-status");
      var button = form.querySelector("button[type=submit]");
      function show(text) { status.textContent = text; status.hidden = false; }
      function fallback() {
        var f = form.elements;
        if (form.id !== "contact-form" || !(SITE.email || SITE.whatsapp)) {
          show("Sorry, this could not be sent right now. Please try again in a few minutes.");
          return;
        }
        var subject = f.subject.value + " – " + f.name.value;
        var body = f.message.value + "\n\nName: " + f.name.value + "\nEmail: " + f.email.value +
          (f.phone.value ? "\nPhone: " + f.phone.value : "");
        if (SITE.email) {
          location.href = "mailto:" + SITE.email + "?subject=" + encodeURIComponent(subject) +
            "&body=" + encodeURIComponent(body);
          show("Your email app should open with the message ready. Press Send there.");
        } else {
          window.open("https://wa.me/" + SITE.whatsapp.replace(/\D/g, "") + "?text=" +
            encodeURIComponent(subject + "\n\n" + body), "_blank", "noopener");
          show("WhatsApp should open with the message ready. Press Send there.");
        }
      }
      // A form that checks an email code first (register.php): the answer {need_code: true} shows the code
      // box; "send a new code" sends the form again without the code.
      var codeStep = form.querySelector("[data-code-step]"), resend = false;
      function askCode() {
        if (!codeStep) return;
        var first = codeStep.hidden, input = codeStep.querySelector("input");
        codeStep.hidden = false;
        input.required = true;
        if (button.getAttribute("data-code-label")) button.textContent = button.getAttribute("data-code-label");
        if (first) input.focus();
      }
      form.querySelectorAll("[data-resend-code]").forEach(function (b) {
        b.addEventListener("click", function () {
          var input = codeStep && codeStep.querySelector("input");
          if (input) { input.value = ""; input.required = false; }
          resend = true;
          if (form.requestSubmit) form.requestSubmit(); else form.dispatchEvent(new Event("submit", { cancelable: true }));
        });
      });
      form.addEventListener("submit", function (e) {
        e.preventDefault();
        var again = resend;
        resend = false;
        if (!form.reportValidity()) return;
        var body = new FormData(form);
        if (again) body.append("resend", "1");
        button.disabled = true;
        show("Sending…");
        fetch(form.getAttribute("action"), {
          method: "POST", body: body, headers: { "Accept": "application/json" }
        })
          .then(function (r) {
            var type = r.headers.get("Content-Type") || "";
            if (type.indexOf("application/json") === -1) throw new Error("no PHP");
            return r.json().then(function (data) { return { ok: r.ok, data: data }; });
          })
          .then(function (res) {
            show(res.data.message || (res.ok ? "Thank you." : "Please check the form."));
            if (res.data.need_code) askCode();
            else if (res.ok && res.data.ok) form.reset();
            if (res.data.ok && res.data.redirect) setTimeout(function () { location.href = res.data.redirect; }, 1200);
          })
          .catch(fallback)
          .then(function () { button.disabled = false; });
      });
    });
  });
})();

// After the page has fully loaded (so it never makes the page slower):
// 1. the website's automatic jobs get their chance to run, in a request of their own (tick.php), at most
//    every 4 minutes from one browser; the server runs them only when they are on and due;
// 2. the "Ask us" chat (assets/chat.js, which talks to chat.php) is loaded: on every page, but not in the admin,
//    during an exam, or on pages made for printing (a page can also say no with <body data-no-chat>).
(function () {
  var me = document.currentScript, version = me && /\?v=[\w.-]+$/.test(me.src) ? me.src.slice(me.src.indexOf("?v=")) : "";
  var later = function (fn, ms) {
    var go = function () { setTimeout(function () { if (window.requestIdleCallback) requestIdleCallback(fn, { timeout: 2000 }); else fn(); }, ms); };
    if (document.readyState === "complete") go(); else window.addEventListener("load", go);
  };
  later(function () {
    var KEY = "sco-tick", now = Date.now(), last = 0;
    try { last = +localStorage.getItem(KEY) || 0; localStorage.setItem(KEY, String(now)); } catch (e) {}
    if (now - last < 240000) return;
    try {
      if (navigator.sendBeacon) navigator.sendBeacon("tick.php", "");
      else if (window.fetch) fetch("tick.php", { method: "POST", credentials: "omit", keepalive: true }).catch(function () {});
    } catch (e) {}
  }, 1500);
  later(function () {
    var b = document.body;
    if (!b || !window.fetch || b.hasAttribute("data-no-chat") || document.querySelector("script[data-chat-loaded]") ||
        /(^|\s)(admin|taking-exam|qp|cert-page|marksheet-page)(\s|$)/.test(b.className)) return;
    var s = document.createElement("script");
    s.setAttribute("data-chat-loaded", "");
    s.src = "/assets/chat.js" + version;
    s.async = true;
    b.appendChild(s);
  }, 800);
})();

// Student Cart Online as an app: the site can be installed on a phone or computer (manifest.webmanifest,
// sw.js). A bar at the bottom offers "Install"; its × closes it (not shown again for 30 days), and
// "📲 Install app" in the footer brings it back. iPhones and iPads have no install button in the
// browser: there the bar says how to add the site to the home screen.
(function () {
  if (!document.body) return;
  var swOk = "serviceWorker" in navigator && (location.protocol === "https:" || /^(localhost|127\.0\.0\.1)$/.test(location.hostname));
  if (swOk) {
    window.addEventListener("load", function () { navigator.serviceWorker.register("/sw.js").catch(function () {}); });
  }
  var app = (window.matchMedia && window.matchMedia("(display-mode: standalone)").matches) || window.navigator.standalone === true;
  if (app) { document.documentElement.classList.add("is-app"); return; }

  var KEY = "sco-install-closed", DAYS = 30;
  var store = function (value) { try { if (value === null) localStorage.removeItem(KEY); else localStorage.setItem(KEY, value); } catch (e) {} };
  var closedRecently = function () {
    var at = 0;
    try { at = parseInt(localStorage.getItem(KEY) || "0", 10) || 0; } catch (e) {}
    return at > 0 && Date.now() - at < DAYS * 86400000;
  };
  var body = document.body;
  // Not over an exam that is running, nor in the admin.
  var quiet = body.classList.contains("taking-exam") || body.classList.contains("admin");
  var ua = navigator.userAgent || "";
  var ios = /iPhone|iPad|iPod/.test(ua) || (navigator.platform === "MacIntel" && navigator.maxTouchPoints > 1);
  var iosSafari = ios && /Safari/.test(ua) && !/CriOS|FxiOS|EdgiOS|OPiOS|GSA\//.test(ua);
  var deferred = null, bar = null, footBtn = null;

  var hide = function () {
    if (bar) bar.hidden = true;
    body.classList.remove("has-install-bar");
  };
  var build = function () {
    if (bar) return bar;
    bar = document.createElement("div");
    bar.className = "install-bar";
    bar.setAttribute("role", "dialog");
    bar.setAttribute("aria-label", "Install the Student Cart Online app");
    bar.hidden = true;
    bar.innerHTML =
      '<img class="install-icon" src="/assets/icon-192.png" alt="" width="48" height="48">' +
      '<div class="install-text"><strong>Install the Student Cart Online app</strong>' +
      '<span data-install-msg></span></div>' +
      '<button class="btn btn-primary btn-sm" type="button" data-install-go>Install</button>' +
      '<button class="install-close" type="button" data-install-close aria-label="Close" title="Close">&times;</button>';
    body.appendChild(bar);
    bar.querySelector("[data-install-close]").addEventListener("click", function () {
      store(String(Date.now()));
      hide();
    });
    bar.querySelector("[data-install-go]").addEventListener("click", function () {
      if (!deferred) return;
      var ask = deferred;
      deferred = null;
      if (footBtn) footBtn.hidden = true;
      ask.prompt();
      (ask.userChoice || Promise.resolve({})).then(function (choice) {
        if (choice && choice.outcome === "dismissed") store(String(Date.now()));
        hide();
      }).catch(hide);
    });
    return bar;
  };
  var show = function () {
    if (quiet || (!deferred && !iosSafari)) return;
    build();
    var msg = bar.querySelector("[data-install-msg]");
    var go = bar.querySelector("[data-install-go]");
    if (deferred) {
      msg.textContent = "Open your exams, results and notes in one tap – on your phone or computer.";
      go.hidden = false;
    } else {
      msg.textContent = "Tap the Share button (the square with an arrow), then “Add to Home Screen”.";
      go.hidden = true;
    }
    bar.hidden = false;
    body.classList.add("has-install-bar");
  };
  var footer = function () {
    if (footBtn || quiet) return;
    var place = document.querySelector(".site-footer .footer-bottom");
    if (!place) return;
    footBtn = document.createElement("button");
    footBtn.type = "button";
    footBtn.className = "install-foot";
    footBtn.textContent = "📲 Install app";
    footBtn.addEventListener("click", function () { store(null); show(); });
    place.appendChild(footBtn);
  };

  window.addEventListener("beforeinstallprompt", function (e) {
    e.preventDefault();          // our own bar, not the browser's
    deferred = e;
    footer();
    if (footBtn) footBtn.hidden = false;
    if (!closedRecently()) show();
  });
  window.addEventListener("appinstalled", function () {
    deferred = null;
    hide();
    if (footBtn) footBtn.hidden = true;
  });
  if (iosSafari) {
    footer();
    if (!closedRecently()) setTimeout(show, 1500);
  }
    // A bought video course: no right-click “Save video as…” on the player.
    var courseVideo = document.getElementById("course-video");
    if (courseVideo) courseVideo.addEventListener("contextmenu", function (e) { e.preventDefault(); });
    // The order page: “Copy” next to the UPI ID.
    document.querySelectorAll("[data-copy]").forEach(function (b) {
      b.addEventListener("click", function () {
        var text = b.getAttribute("data-copy"), done = function () { b.textContent = "Copied ✓"; setTimeout(function () { b.textContent = "Copy"; }, 2000); };
        if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done, function () {});
        else { var t = document.createElement("textarea"); t.value = text; document.body.appendChild(t); t.select(); try { document.execCommand("copy"); done(); } catch (e) {} t.remove(); }
      });
    });
})();

// Live updates: what the admin changes (an exam, the shop, a notice, the sliders, the logo, a setting…) and a
// new copy of the website reach everyone who has a page or the app open. The newest version (version.php)
// is asked for when the visitor comes back to the page, and every 10 minutes while they look at it. If it
// changed, a page the visitor has typed nothing into loads again by itself when they come back; otherwise a
// bar offers "Refresh". The installed app gets its new service worker at the same time. Never in the admin,
// during an exam, or on pages made for printing (a page can also say no with <body data-no-live>).
(function () {
  var b = document.body;
  if (!b || !window.fetch || b.hasAttribute("data-no-live") ||
      /(^|\s)(admin|taking-exam|qp|cert-page|marksheet-page)(\s|$)/.test(b.className)) return;
  var meta = document.querySelector('meta[name="site-rev"]');
  var mine = meta ? meta.getAttribute("content") || "" : "";
  var posted = !!(meta && meta.hasAttribute("data-post"));   // a page made by a sent form: loading it again would send it again
  var EVERY = 600000, AWAY = 30000, KEY = "sco-live-reload";
  var typed = false, busy = false, bar = null, hiddenAt = 0, lastCheck = Date.now();

  document.addEventListener("input", function (e) {
    var t = e.target;
    if (t && t.closest && t.closest("form")) typed = true;
  }, true);
  var calm = function () {
    var chat = document.getElementById("chat-input");
    return !typed && !(chat && chat.value.trim()) && !document.querySelector("dialog[open]");
  };
  var reload = function () {
    try { sessionStorage.setItem(KEY, String(Date.now())); } catch (e) {}
    if (posted) location.replace(location.pathname + location.search);
    else location.reload();
  };
  var reloadedJustNow = function () {
    var at = 0;
    try { at = +sessionStorage.getItem(KEY) || 0; } catch (e) {}
    return Date.now() - at < 60000;
  };
  var show = function () {
    if (!bar) {
      bar = document.createElement("div");
      bar.className = "live-bar";
      bar.setAttribute("role", "status");
      bar.innerHTML = '<span class="live-text"><strong>✨ This website was just updated.</strong> Refresh to see what is new.</span>' +
        '<button class="btn btn-primary btn-sm" type="button" data-live-go>Refresh</button>' +
        '<button class="install-close" type="button" data-live-close aria-label="Close" title="Close">&times;</button>';
      b.appendChild(bar);
      bar.querySelector("[data-live-go]").addEventListener("click", reload);
      bar.querySelector("[data-live-close]").addEventListener("click", function () { bar.hidden = true; b.classList.remove("has-live-bar"); });
    }
    bar.hidden = false;
    b.classList.add("has-live-bar");
  };
  var check = function (back) {
    if (busy || navigator.onLine === false) return;
    busy = true;
    lastCheck = Date.now();
    fetch("/version.php", { cache: "no-store", credentials: "omit" })
      .then(function (r) { return r.ok ? r.json() : null; })
      .then(function (d) {
        busy = false;
        var v = d && typeof d.v === "string" ? d.v : "";
        if (!v || v === mine) return;
        if (!mine) { mine = v; return; }   // a page without a version (the .html pages): this is the one it was made with
        mine = v;
        // The app gets its new service worker first (at most 1.5 seconds), then the page loads again or shows the bar.
        var swDone = new Promise(function (done) {
          setTimeout(done, 1500);
          if (navigator.serviceWorker && navigator.serviceWorker.getRegistration) {
            navigator.serviceWorker.getRegistration().then(function (reg) { return reg && reg.update(); }).then(done, done);
          } else done();
        });
        if (back && !posted && calm() && !reloadedJustNow()) swDone.then(function () { if (calm()) reload(); else show(); });
        else show();
      })
      .catch(function () { busy = false; });
  };
  document.addEventListener("visibilitychange", function () {
    if (document.visibilityState === "hidden") { hiddenAt = Date.now(); return; }
    var now = Date.now(), back = hiddenAt > 0 && now - hiddenAt >= AWAY;
    if (back || now - lastCheck >= EVERY) check(back);
  });
  window.addEventListener("pageshow", function (e) { if (e.persisted) check(true); });   // back to a page the browser kept
  window.addEventListener("online", function () { check(false); });
  setInterval(function () {
    if (document.visibilityState !== "hidden" && Date.now() - lastCheck >= EVERY) check(false);
  }, 60000);
  if (!mine) {
    var first = function () { setTimeout(function () { check(false); }, 3000); };
    if (document.readyState === "complete") first(); else window.addEventListener("load", first);
  }
})();

// A smaller copy of a picture (at most max pixels on its longest side), as WebP where the browser can make it
// (it keeps see-through parts), else JPEG; null when the picture is small already or cannot be made smaller here.
function shrinkPicture(file, max) {
  return new Promise(function (ok, fail) {
    var url = URL.createObjectURL(file), img = new Image();
    img.onload = function () {
      var w = img.naturalWidth, h = img.naturalHeight;
      URL.revokeObjectURL(url);
      if (!w || !h) return fail(new Error("no size"));
      var scale = Math.min(1, max / Math.max(w, h));
      if (scale === 1 && file.size <= 350000) return ok(null);
      var c = document.createElement("canvas");
      c.width = Math.max(1, Math.round(w * scale));
      c.height = Math.max(1, Math.round(h * scale));
      var g = c.getContext("2d");
      if (!g || !c.toBlob) return fail(new Error("no canvas"));
      g.imageSmoothingQuality = "high";
      var name = (file.name || "picture").replace(/\.[^.]*$/, "") || "picture";
      var jpeg = function () {
        var j = document.createElement("canvas");             // JPEG has no see-through parts: put them on white
        j.width = c.width; j.height = c.height;
        var jg = j.getContext("2d");
        jg.fillStyle = "#fff";
        jg.fillRect(0, 0, j.width, j.height);
        jg.drawImage(c, 0, 0);
        j.toBlob(function (b) { ok(b ? new File([b], name + ".jpg", { type: "image/jpeg" }) : null); }, "image/jpeg", 0.85);
      };
      g.drawImage(img, 0, 0, c.width, c.height);
      c.toBlob(function (b) {
        if (b && b.type === "image/webp") return ok(new File([b], name + ".webp", { type: "image/webp" }));
        if (file.type === "image/png" && file.size <= 1500000) return ok(null);   // a small PNG (maybe see-through) stays as it is
        jpeg();
      }, "image/webp", 0.82);
    };
    img.onerror = function () { URL.revokeObjectURL(url); fail(new Error("not a picture")); };
    img.src = url;
  });
}

// The home page's sliders (index.html). Hero: the welcome slide, then the admin's slides and the
// newest exam, notice, notes, PDF, e-book and video course (slides.php; Admin → Settings → Home page
// sliders), with arrows, dots, swiping and autoplay that stops while the visitor points at it or uses
// it. Features: the cards slide sideways, by themselves and with arrows; the admin's own cards replace
// the standard ones. Once the admin's list has taken over ("managed"), it decides everything: the
// welcome slide is changed, moved or left out as it says, and so are the cards. Without slides.php
// (or with nothing in it) the page stays as it is.
(function () {
  var hero = document.querySelector("[data-hero-slider]");
  var feat = document.querySelector("[data-feature-slider]");
  if (!hero && !feat) return;
  var still = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;

  function el(tag, cls, text) {
    var e = document.createElement(tag);
    if (cls) e.className = cls;
    if (text != null && text !== "") e.textContent = text;
    return e;
  }
  function safeLink(u) {
    u = String(u || "");
    return /^(https:\/\/|[a-z0-9#][a-z0-9._\/#?=&%+-]*$)/i.test(u) && !/^(javascript|data|vbscript):/i.test(u) ? u : "";
  }
  var ART = { exam: "📝", notice: "📢", notes: "📒", pdf: "📄", ebook: "📚", video: "🎬", other: "✨" };

  function heroText(s, box) {
    if (s.category_text) box.appendChild(el("span", "ex-badge", s.category_text));
    box.appendChild(el("h2", "ex-slide-h", s.title));
    if (s.body) box.appendChild(el("p", "ex-lead", s.body));
    var link = safeLink(s.link);
    if (link) {
      var btns = el("div", "ex-btns");
      var a = el("a", "ex-btn ex-btn-sun", (s.button || "Open") + " →");
      a.href = link;
      if (/^https:/i.test(link)) { a.target = "_blank"; a.rel = "noopener"; }
      btns.appendChild(a);
      box.appendChild(btns);
    }
    return box;
  }

  // A slide with a picture fills the whole hero: the whole picture as big as it goes over a soft copy of itself
  // ("fit", the default), or the picture covering the hero ("fill"; Admin → Home page sliders → Pictures).
  function heroSlide(s, fill) {
    var img = safeLink(s.image), slide;
    if (img) {
      slide = el("div", "ex-slide ex-slide-full" + (fill ? " is-fill" : ""));
      var bg = el("div", "ex-slide-bg");
      bg.setAttribute("aria-hidden", "true");
      bg.style.backgroundImage = 'url("' + img.replace(/["\\\n]/g, "") + '")';
      slide.appendChild(bg);
      var im = el("img", "ex-slide-img");
      im.src = img; im.alt = s.title || ""; im.decoding = "async";
      slide.appendChild(im);
      slide.appendChild(heroText(s, el("div", "ex-wrap ex-slide-cap")));
    } else {
      slide = el("div", "ex-wrap ex-hero-grid ex-slide");
      slide.appendChild(heroText(s, el("div")));
      var art = el("div", "ex-slide-art", ART[s.category] || ART.other);
      art.setAttribute("aria-hidden", "true");
      slide.appendChild(art);
    }
    slide.setAttribute("role", "group");
    slide.setAttribute("aria-roledescription", "slide");
    slide.setAttribute("aria-label", s.title || "Slide");
    return slide;
  }

  function same(a, b) { return String(a || "").replace(/\s+/g, " ").trim() === String(b || "").replace(/\s+/g, " ").trim(); }

  // The page's own welcome slide with the admin's words, button and link (its exam preview and ticks stay).
  // Says whether anything differs from the page's own copy.
  function editWelcome(w, s) {
    var changed = false;
    var h1 = w.querySelector("h1");
    if (h1 && !same(h1.textContent, s.title)) { h1.textContent = s.title; changed = true; }
    var lead = w.querySelector(".ex-lead");
    if (lead && !same(lead.textContent, s.body)) { lead.textContent = s.body || ""; lead.hidden = !s.body; changed = true; }
    var btn = w.querySelector(".ex-btn-sun"), link = safeLink(s.link);
    if (btn) {
      var text = (s.button || "Open") + " →";
      if (!link) { btn.hidden = true; changed = true; }
      else if (btn.getAttribute("href") !== link || !same(btn.textContent, text)) {
        btn.setAttribute("href", link);
        btn.textContent = text;
        if (/^https:/i.test(link)) { btn.target = "_blank"; btn.rel = "noopener"; }
        changed = true;
      }
    }
    return changed;
  }

  // Returns whether the welcome slide is not the page's own any more (index.html then hides the hero for a moment
  // on the next visit, until this has run, so the old one does not flash first).
  function startHero(list, fit, managed) {
    var box = hero.querySelector(".ex-slides");
    if (!box) return false;
    list = list.filter(function (s) { return s && s.title; });
    if (!list.length) return false;                    // nothing (or everything hidden): the page's own welcome slide stays
    var welcome = box.querySelector(".ex-slide"), own = false;
    if (managed) {
      var kept = false;
      list.forEach(function (s, i) {
        if (s.std === "welcome" && welcome && !kept && !safeLink(s.image)) {
          if (editWelcome(welcome, s) || i > 0) own = true;
          box.appendChild(welcome);                       // where the admin put it
          kept = true;
        } else box.appendChild(heroSlide(s, fit === "fill"));
      });
      if (welcome && !kept) { welcome.parentNode.removeChild(welcome); own = true; }
    } else {
      list.forEach(function (s) { box.appendChild(heroSlide(s, fit === "fill")); });
    }
    var slides = box.querySelectorAll(".ex-slide");
    slides.forEach(function (s, j) { s.classList.toggle("is-on", j === 0); });
    if (box.querySelector(".ex-slide-full")) {
      hero.classList.add("has-pics");
      // The hero is one screen under the header: measure the header (it is taller on computers).
      var head = document.querySelector(".site-header");
      var fitHeight = function () { if (head) hero.style.setProperty("--hdr", head.offsetHeight + "px"); };
      fitHeight();
      window.addEventListener("resize", fitHeight);
    }
    if (slides.length < 2) return own;
    var at = 0, timer = null, held = false;
    var ctl = el("div", "ex-wrap ex-slider-ctl");
    var prev = el("button", "ex-arrow", "◀"), next = el("button", "ex-arrow", "▶");
    prev.type = next.type = "button";
    prev.setAttribute("aria-label", "Previous slide");
    next.setAttribute("aria-label", "Next slide");
    var dots = el("div", "ex-dots");
    slides.forEach(function (s, i) {
      var d = el("button");
      d.type = "button";
      d.setAttribute("aria-label", "Slide " + (i + 1) + " of " + slides.length);
      d.addEventListener("click", function () { go(i); stop(); });
      dots.appendChild(d);
    });
    ctl.appendChild(prev); ctl.appendChild(dots); ctl.appendChild(next);
    hero.appendChild(ctl);
    function go(i) {
      at = (i + slides.length) % slides.length;
      slides.forEach(function (s, j) {
        var on = j === at;
        s.classList.toggle("is-on", on);
        s.setAttribute("aria-hidden", on ? "false" : "true");
        if ("inert" in s) s.inert = !on;
      });
      dots.querySelectorAll("button").forEach(function (d, j) { d.setAttribute("aria-current", j === at ? "true" : "false"); });
    }
    function play() {
      if (still || held || timer) return;
      timer = setInterval(function () { if (!document.hidden) go(at + 1); }, 6500);
    }
    function stop() { if (timer) { clearInterval(timer); timer = null; } }
    prev.addEventListener("click", function () { go(at - 1); stop(); held = true; });
    next.addEventListener("click", function () { go(at + 1); stop(); held = true; });
    // The hero fills the screen, so it pauses only while the mouse is on the arrows and dots (not anywhere over it).
    ctl.addEventListener("mouseenter", stop);
    ctl.addEventListener("mouseleave", play);
    hero.addEventListener("focusin", stop);
    var x0 = null;
    hero.addEventListener("touchstart", function (e) { x0 = e.touches[0].clientX; stop(); }, { passive: true });
    hero.addEventListener("touchend", function (e) {
      if (x0 === null) return;
      var dx = e.changedTouches[0].clientX - x0;
      x0 = null;
      if (Math.abs(dx) > 45) { go(at + (dx < 0 ? 1 : -1)); held = true; }
    }, { passive: true });
    hero.addEventListener("keydown", function (e) {
      if (e.key === "ArrowRight") { go(at + 1); stop(); held = true; }
      else if (e.key === "ArrowLeft") { go(at - 1); stop(); held = true; }
    });
    go(0);
    play();
    return own;
  }

  var COLORS = ["c-blue", "c-green", "c-sun", "c-org", "c-purple", "c-pink"];
  var STD_COLORS = { "card-1": "c-orange c-org", "card-2": "c-green", "card-3": "c-blue", "card-4": "c-purple",
                     "card-5": "c-pink", "card-6": "c-sun", "card-7": "c-green", "card-8": "c-blue" };   // as in index.html
  function startFeatures(list, managed) {
    if (!feat) return;
    list = list.filter(function (f) { return f && f.title; });
    if (managed && !list.length) {                     // the admin took every card off: no empty features part
      var sec = feat.closest ? feat.closest("section") : null;
      if (sec) sec.hidden = true;
      return;
    }
    if (list.length) {
      feat.textContent = "";
      list.forEach(function (f, i) {
        var card = el("div", "ex-card");
        var icon = el("div", "i " + (STD_COLORS[f.std] || COLORS[i % COLORS.length]));
        icon.setAttribute("aria-hidden", "true");
        var img = safeLink(f.image);
        if (img) { var im = el("img"); im.src = img; im.alt = ""; im.loading = "lazy"; icon.appendChild(im); }
        else icon.textContent = f.icon || ART.other;
        card.appendChild(icon);
        var h = el("h3", "", f.title);
        var link = safeLink(f.link);
        if (link) { h.textContent = ""; var a = el("a", "", f.title); a.href = link; h.appendChild(a); }
        card.appendChild(h);
        if (f.body) card.appendChild(el("p", "", f.body));
        feat.appendChild(card);
      });
    }
    var cards = feat.children;
    if (cards.length < 2) return;
    feat.classList.add("ex-carousel");
    var ctl = el("div", "ex-car-ctl");
    var prev = el("button", "", "◀"), next = el("button", "", "▶");
    prev.type = next.type = "button";
    prev.setAttribute("aria-label", "Previous features");
    next.setAttribute("aria-label", "Next features");
    ctl.appendChild(prev); ctl.appendChild(next);
    feat.parentNode.insertBefore(ctl, feat.nextSibling);
    var timer = null, held = false;
    function step() { return cards[0].getBoundingClientRect().width + 17.6; }
    function move(dir) {
      var max = feat.scrollWidth - feat.clientWidth - 4;
      if (dir > 0 && feat.scrollLeft >= max) feat.scrollTo({ left: 0 });
      else if (dir < 0 && feat.scrollLeft <= 4) feat.scrollTo({ left: feat.scrollWidth });
      else feat.scrollBy({ left: dir * step() });
    }
    function play() {
      if (still || held || timer) return;
      timer = setInterval(function () { if (!document.hidden) move(1); }, 3800);
    }
    function stop() { if (timer) { clearInterval(timer); timer = null; } }
    prev.addEventListener("click", function () { move(-1); stop(); held = true; });
    next.addEventListener("click", function () { move(1); stop(); held = true; });
    [feat, ctl].forEach(function (n) {
      n.addEventListener("mouseenter", stop);
      n.addEventListener("mouseleave", play);
      n.addEventListener("focusin", stop);
    });
    feat.addEventListener("touchstart", function () { stop(); held = true; }, { passive: true });
    feat.addEventListener("keydown", function (e) {
      if (e.key === "ArrowRight") { e.preventDefault(); move(1); stop(); held = true; }
      else if (e.key === "ArrowLeft") { e.preventDefault(); move(-1); stop(); held = true; }
    });
    if ("IntersectionObserver" in window) {
      new IntersectionObserver(function (seen) {
        if (seen[0].isIntersecting) play(); else stop();
      }).observe(feat);
    } else play();
  }

  var done = false;
  function run(data) {
    if (done) return;
    done = true;
    var loaded = !!data;
    data = data || {};
    var own = false;
    try {
      if (hero) own = startHero(Array.isArray(data.hero) ? data.hero : [], data.hero_fit, !!data.managed);
      startFeatures(Array.isArray(data.features) ? data.features : [], !!data.managed);
    } finally {
      document.documentElement.classList.remove("hero-wait");
      try { if (loaded) localStorage.setItem("sco-hero-own", own ? "1" : "0"); } catch (e) { /* private mode */ }
    }
  }
  if (!window.fetch) { run(null); return; }
  fetch("slides.php", { credentials: "same-origin", headers: { Accept: "application/json" } })
    .then(function (r) { return r.ok && /json/.test(r.headers.get("Content-Type") || "") ? r.json() : null; })
    .then(run, function () { run(null); });
})();
