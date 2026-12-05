/*
 * Student Cart Online – website settings.
 *
 * Edit the values below, save, and upload this file again. Nothing else needs changing.
 *
 *   portalUrl  Address of the online exam portal (the Django app), for example
 *              "https://exam.studentcartonline.in" or "https://exam-portal.onrender.com".
 *              The page checks that the portal is running (its /healthz/ address). Then the
 *              Log in / Register / Start exam buttons open it; until then they open this
 *              website's own login.html and register.html (students can register there,
 *              and get their account when the portal starts).
 *   email      Help email address shown on the contact page and in the footer.
 *              Messages from the contact form are sent by contact.php (any cPanel host):
 *              they are saved and emailed to the address in contact-settings.php.
 *   phone      Phone number shown on the contact page, e.g. "+91 98765 43210".
 *   whatsapp   WhatsApp number with country code and no spaces or +, e.g. "919876543210".
 *   notice     Short announcement shown in a bar at the top of every page ("" for none).
 *
 * The website admin (admin.html → Settings) changes these values for you.
 */
var SITE = {
  portalUrl: "https://exam.studentcartonline.in",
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

  ready(function () {
    var portal = (SITE.portalUrl || "").replace(/\/+$/, "");

    // Buttons that open the exam portal: <a href="login.html" data-portal="/accounts/login/">.
    // They open the portal when it answers; otherwise they keep the website's own page
    // (login.html / register.html), which works without the portal.
    function portalLinks(live) {
      document.querySelectorAll("[data-portal]").forEach(function (a) {
        if (!a.hasAttribute("data-fallback")) a.setAttribute("data-fallback", a.getAttribute("href"));
        a.href = live ? portal + a.getAttribute("data-portal") : a.getAttribute("data-fallback");
      });
    }

    // login.html and register.html: go straight to the portal's page when it runs,
    // otherwise show the website's own version.
    var gateway = document.body.getAttribute("data-gateway");
    function showOffline() {
      document.querySelectorAll("[data-gateway-wait]").forEach(function (el) { el.hidden = true; });
      document.querySelectorAll("[data-gateway-offline]").forEach(function (el) { el.hidden = false; });
    }
    var offlineTimer = gateway ? setTimeout(showOffline, 4000) : null;

    portalLinks(false);
    var checked = !portal || !window.fetch ? Promise.resolve(false) :
      fetch(portal + "/healthz/", { mode: "cors", cache: "no-store" })
        .then(function (r) { return r.ok ? r.json() : null; })
        .then(function (data) { return !!(data && data.status === "ok"); })
        .catch(function () { return false; });
    checked.then(function (live) {
      if (live) {
        portalLinks(true);
        if (gateway) { location.replace(portal + gateway); return; }
      }
      if (gateway) { clearTimeout(offlineTimer); showOffline(); }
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

    // Admin pages: ask before deleting, and show whether the exam portal is running.
    document.querySelectorAll("form[data-confirm]").forEach(function (form) {
      form.addEventListener("submit", function (e) {
        if (!window.confirm(form.getAttribute("data-confirm"))) e.preventDefault();
      });
    });
    document.querySelectorAll("[data-portal-status]").forEach(function (el) {
      var url = (el.getAttribute("data-portal-url") || "").replace(/\/+$/, "");
      var check = !url || !window.fetch ? Promise.resolve(false) :
        fetch(url + "/healthz/", { mode: "cors", cache: "no-store" })
          .then(function (r) { return r.ok ? r.json() : null; })
          .then(function (data) { return !!(data && data.status === "ok"); })
          .catch(function () { return false; });
      check.then(function (live) {
        el.innerHTML = "";
        var tag = document.createElement("span");
        tag.className = "tag " + (live ? "tag-green" : "tag-orange");
        tag.textContent = live ? "Running" : "Not running yet";
        el.appendChild(tag);
        el.appendChild(document.createTextNode(" " + url.replace(/^https?:\/\//, "")));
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

    // Mobile menu
    var toggle = document.querySelector(".menu-toggle");
    var links = document.getElementById("nav-links");
    if (toggle && links) {
      toggle.addEventListener("click", function () {
        var open = links.classList.toggle("open");
        toggle.setAttribute("aria-expanded", open ? "true" : "false");
      });
    }

    // Forms sent by PHP (contact.php, register.php): the answer is shown under the form.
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
          })
          .catch(fallback)
          .then(function () { button.disabled = false; });
      });
    });
  });
})();
