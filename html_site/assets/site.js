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

      // "Submit exam" / "Finish exam": asked on the page itself (a browser dialog would leave full screen).
      var ask = document.querySelector("[data-exam-ask]");
      var sendNow = function () {
        submitting = true;
        if (ask) ask.hidden = true;
        examForm.submit();
      };
      examForm.addEventListener("submit", function (e) {
        if (submitting) return;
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
      window.addEventListener("beforeunload", function () { save(); });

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
          fetch("exam.php", { method: "POST", body: data, credentials: "same-origin", keepalive: true })
            .then(function (r) { return r.json(); })
            .then(function (d) {
              if (!d || !d.ok) return;
              leaves = d.leaves;
              if (d.finished) {
                submitting = true;
                window.location.href = d.result;
              } else if (away) {
                showWarning();
              }
            })
            .catch(function () {});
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
          if (window.history && history.pushState) history.pushState({ exam: 1 }, "", window.location.href);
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
        window.addEventListener("beforeunload", function (e) {
          if (active()) { e.preventDefault(); e.returnValue = ""; }
        });
        window.addEventListener("popstate", function () {
          if (!submitting && history.pushState) history.pushState({ exam: 1 }, "", window.location.href);
        });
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
