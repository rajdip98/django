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
 *
 * The website admin (admin.html → Settings) changes these values for you, and puts them back
 * if this file is uploaded again.
 */
var SITE = {
  email: "",
  phone: "",
  whatsapp: "",
  notice: ""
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
      if (/^(exam\.php\?id=\d+|student\.php|exams\.html|shop\.php(\?id=[a-f0-9]{16})?|order\.php\?id=[a-f0-9]{24})$/.test(next)) input.value = next;
    });

    // Exams page: the open exams (written in the website admin).
    var list = document.querySelector("[data-exam-list]");
    if (list) {
      var empty = document.querySelector("[data-exam-empty]");
      var showEmpty = function () { list.innerHTML = ""; if (empty) empty.hidden = false; };
      if (!window.fetch) showEmpty();
      else fetch("exam.php?list=1", { cache: "no-store", headers: { "Accept": "application/json" } })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (data) {
          var exams = (data && data.exams) || [];
          if (!exams.length) { showEmpty(); return; }
          list.innerHTML = "";
          exams.forEach(function (e) {
            var card = el("div", "card exam");
            var tags = el("div");
            if (e.subject) tags.appendChild(el("span", "tag", e.subject));
            if (e.class_level) tags.appendChild(el("span", "tag tag-orange", "Class " + e.class_level));
            card.appendChild(tags);
            card.appendChild(el("h3", "", e.title));
            var meta = el("div", "meta");
            meta.appendChild(el("span", "", "⏱️ " + e.duration + " min"));
            meta.appendChild(el("span", "", "❓ " + e.questions + " questions"));
            if (e.marks) meta.appendChild(el("span", "", "🏅 " + e.marks + " marks"));
            card.appendChild(meta);
            if (e.description) card.appendChild(el("p", "muted", e.description.length > 160 ? e.description.slice(0, 157) + "…" : e.description));
            var a = el("a", "btn btn-primary btn-sm", "Take this exam");
            a.href = e.url;
            card.appendChild(a);
            list.appendChild(card);
          });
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
      var names = {};
      Array.prototype.forEach.call(examForm.elements, function (f) {
        if (/^q\[/.test(f.name)) names[f.name] = true;
      });
      var total = Object.keys(names).length;
      var submitting = false, dirty = false, saveTimer = null;
      var countAnswered = function () {
        var n = 0;
        Object.keys(names).forEach(function (name) {
          var fields = examForm.querySelectorAll('[name="' + name.replace(/"/g, '\\"') + '"]');
          for (var i = 0; i < fields.length; i++) {
            var f = fields[i];
            if (f.type === "radio" ? f.checked : f.value.trim() !== "") { n++; break; }
          }
        });
        if (answeredEl) answeredEl.textContent = n;
        if (note) note.textContent = n === total ? "You have answered every question." :
          "You have answered " + n + " of " + total + " questions.";
        return n;
      };
      var save = function () {
        clearTimeout(saveTimer);
        if (!dirty || submitting || !window.fetch) return;
        dirty = false;
        var data = new FormData(examForm);
        data.set("action", "save");
        fetch("exam.php", { method: "POST", body: data, credentials: "same-origin" })
          .then(function (r) { if (!r.ok && r.status !== 409) dirty = true; })
          .catch(function () { dirty = true; });
      };
      var changed = function () {
        countAnswered();
        dirty = true;
        clearTimeout(saveTimer);
        saveTimer = setTimeout(save, 1500);
      };
      examForm.addEventListener("change", changed);
      examForm.addEventListener("input", function (e) { if (e.target.type !== "radio") changed(); });
      examForm.querySelectorAll("[data-clear]").forEach(function (b) {
        b.addEventListener("click", function () {
          b.closest("fieldset").querySelectorAll("input[type=radio]").forEach(function (r) { r.checked = false; });
          changed();
        });
      });
      setInterval(save, 20000);
      document.addEventListener("visibilitychange", function () { if (document.hidden) save(); });
      countAnswered();

      examForm.addEventListener("submit", function (e) {
        if (submitting) return;
        var left = total - countAnswered();
        var question = (left > 0 ? left + (left === 1 ? " question is" : " questions are") + " not answered. " : "") +
          "Submit your answers now? You cannot change them afterwards.";
        if (!window.confirm(question)) { e.preventDefault(); return; }
        submitting = true;
      });
      window.addEventListener("beforeunload", function () { save(); });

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
    var anyContact = SITE.email || SITE.phone || SITE.whatsapp;
    document.querySelectorAll("[data-if-no-contact]").forEach(function (el) { el.hidden = !!anyContact; });
    document.querySelectorAll("[data-if-contact]").forEach(function (el) { el.hidden = !anyContact; });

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
    document.querySelectorAll("[data-print]").forEach(function (b) {
      b.addEventListener("click", function () { window.print(); });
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
      form.addEventListener("submit", function (e) {
        e.preventDefault();
        if (!form.reportValidity()) return;
        button.disabled = true;
        show("Sending…");
        fetch(form.getAttribute("action"), {
          method: "POST", body: new FormData(form), headers: { "Accept": "application/json" }
        })
          .then(function (r) {
            var type = r.headers.get("Content-Type") || "";
            if (type.indexOf("application/json") === -1) throw new Error("no PHP");
            return r.json().then(function (data) { return { ok: r.ok, data: data }; });
          })
          .then(function (res) {
            show(res.data.message || (res.ok ? "Thank you." : "Please check the form."));
            if (res.ok && res.data.ok) form.reset();
            if (res.data.ok && res.data.redirect) setTimeout(function () { location.href = res.data.redirect; }, 1200);
          })
          .catch(fallback)
          .then(function () { button.disabled = false; });
      });
    });
  });
})();
