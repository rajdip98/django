/*
 * Student Cart Online – website settings.
 *
 * Edit the values below, save, and upload this file again. Nothing else needs changing.
 *
 *   portalUrl  Address of the online exam portal (the Django app), for example
 *              "https://exam.studentcartonline.in" or "https://exam-portal.onrender.com".
 *              Leave it empty ("") until the portal is live: the Log in / Register buttons
 *              then open the contact page with an "opening soon" note.
 *   email      Help email address shown on the contact page and in the footer.
 *   phone      Phone number shown on the contact page, e.g. "+91 98765 43210".
 *   whatsapp   WhatsApp number with country code and no spaces or +, e.g. "919876543210".
 */
var SITE = {
  portalUrl: "",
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

    // Buttons that open the exam portal: <a data-portal="/accounts/login/">
    document.querySelectorAll("[data-portal]").forEach(function (a) {
      a.href = portal ? portal + a.getAttribute("data-portal") : "contact.html?soon=1";
    });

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

    // Contact form: opens the visitor's email app (or WhatsApp) with the message filled in.
    var form = document.getElementById("contact-form");
    if (form) {
      form.addEventListener("submit", function (e) {
        e.preventDefault();
        var f = form.elements;
        var subject = f.subject.value + " – " + f.name.value;
        var body = f.message.value + "\n\nName: " + f.name.value + "\nEmail: " + f.email.value +
          (f.phone.value ? "\nPhone: " + f.phone.value : "");
        var status = document.getElementById("form-status");
        if (SITE.email) {
          location.href = "mailto:" + SITE.email + "?subject=" + encodeURIComponent(subject) +
            "&body=" + encodeURIComponent(body);
          status.textContent = "Your email app should open with the message ready. Press Send there.";
        } else if (SITE.whatsapp) {
          window.open("https://wa.me/" + SITE.whatsapp.replace(/\D/g, "") + "?text=" +
            encodeURIComponent(subject + "\n\n" + body), "_blank", "noopener");
          status.textContent = "WhatsApp should open with the message ready. Press Send there.";
        } else {
          status.textContent = "Contact details have not been added to this website yet. Please try again later.";
        }
        status.hidden = false;
      });
    }
  });
})();
