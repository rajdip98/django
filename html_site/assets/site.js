/*
 * Student Cart Online – website settings.
 *
 * Edit the values below, save, and upload this file again. Nothing else needs changing.
 *
 *   portalUrl  Address of the online exam portal (the Django app), for example
 *              "https://exam.studentcartonline.in" or "https://exam-portal.onrender.com".
 *              The page checks that the portal is running (its /healthz/ address); until it
 *              is, or when this is empty, the Log in / Register / Start exam buttons open
 *              the contact page with an "opening soon" note.
 *   email      Help email address shown on the contact page and in the footer.
 *              Messages from the contact form are sent by contact.php (any cPanel host):
 *              they are saved and emailed to the address in contact-settings.php.
 *   phone      Phone number shown on the contact page, e.g. "+91 98765 43210".
 *   whatsapp   WhatsApp number with country code and no spaces or +, e.g. "919876543210".
 */
var SITE = {
  portalUrl: "https://exam.studentcartonline.in",
  email: "",
  phone: "",
  whatsapp: ""
};

(function () {
  "use strict";

  function ready(fn) {
    if (document.readyState !== "loading") fn();
    else document.addEventListener("DOMContentLoaded", fn);
  }

  ready(function () {
    var portal = (SITE.portalUrl || "").replace(/\/+$/, "");

    // Buttons that open the exam portal: <a data-portal="/accounts/login/">. They open the
    // portal when it answers, otherwise the contact page with an "opening soon" note.
    function portalLinks(live) {
      document.querySelectorAll("[data-portal]").forEach(function (a) {
        a.href = live ? portal + a.getAttribute("data-portal") : "contact.html?soon=1";
      });
      var soonNote = document.getElementById("soon");
      if (live && soonNote) soonNote.hidden = true;
    }
    portalLinks(false);
    if (portal && window.fetch) {
      fetch(portal + "/healthz/", { mode: "cors", cache: "no-store" })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (data) { if (data && data.status === "ok") portalLinks(true); })
        .catch(function () { /* not running yet: keep the "opening soon" links */ });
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

    // "Opening soon" note on contact.html?soon=1
    if (/[?&]soon=1/.test(location.search)) {
      var soon = document.getElementById("soon");
      if (soon) soon.hidden = false;
    }

    // Year in the footer
    document.querySelectorAll("[data-year]").forEach(function (el) { el.textContent = new Date().getFullYear(); });

    // Mobile menu
    var toggle = document.querySelector(".menu-toggle");
    var links = document.getElementById("nav-links");
    if (toggle && links) {
      toggle.addEventListener("click", function () {
        var open = links.classList.toggle("open");
        toggle.setAttribute("aria-expanded", open ? "true" : "false");
      });
    }

    // Contact form: sent to contact.php, which saves the message and emails it to the site owner.
    // Where PHP is not available, the visitor's email app (or WhatsApp) opens with the message.
    var form = document.getElementById("contact-form");
    if (form) {
      var status = document.getElementById("form-status");
      var button = form.querySelector("button[type=submit]");
      function show(text) { status.textContent = text; status.hidden = false; }
      function fallback() {
        var f = form.elements;
        var subject = f.subject.value + " – " + f.name.value;
        var body = f.message.value + "\n\nName: " + f.name.value + "\nEmail: " + f.email.value +
          (f.phone.value ? "\nPhone: " + f.phone.value : "");
        if (SITE.email) {
          location.href = "mailto:" + SITE.email + "?subject=" + encodeURIComponent(subject) +
            "&body=" + encodeURIComponent(body);
          show("Your email app should open with the message ready. Press Send there.");
        } else if (SITE.whatsapp) {
          window.open("https://wa.me/" + SITE.whatsapp.replace(/\D/g, "") + "?text=" +
            encodeURIComponent(subject + "\n\n" + body), "_blank", "noopener");
          show("WhatsApp should open with the message ready. Press Send there.");
        } else {
          show("Sorry, the message could not be sent right now. Please try again in a few minutes.");
        }
      }
      form.addEventListener("submit", function (e) {
        e.preventDefault();
        if (!form.reportValidity()) return;
        button.disabled = true;
        show("Sending…");
        fetch(form.getAttribute("action") || "contact.php", {
          method: "POST", body: new FormData(form), headers: { "Accept": "application/json" }
        })
          .then(function (r) {
            var type = r.headers.get("Content-Type") || "";
            if (type.indexOf("application/json") === -1) throw new Error("no PHP");
            return r.json().then(function (data) { return { ok: r.ok, data: data }; });
          })
          .then(function (res) {
            show(res.data.message || (res.ok ? "Thank you. Your message has been sent." : "Please check the form."));
            if (res.ok && res.data.ok) form.reset();
          })
          .catch(fallback)
          .then(function () { button.disabled = false; });
      });
    }
  });
})();
