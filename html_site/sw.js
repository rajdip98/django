/*
 * Student Cart Online as an app (installed on a phone or computer): this service worker only
 * shows a friendly "You are offline" page when there is no internet. Every page still comes
 * fresh from the server (nothing is kept, so exams, results, payments and whatever the admin
 * changes are always up to date), and forms, payments, downloads and the admin are never touched.
 * When the website changes, assets/site.js asks the browser for this file again (live updates).
 * Change VERSION (and the style sheet's ?v=) when the offline page or the style sheet changes.
 */
var VERSION = "sco-20271217";
var OFFLINE = "/offline.html";
var KEEP = [OFFLINE, "/assets/style.css?v=20271217", "/assets/favicon.svg", "/assets/icon-192.png"];

self.addEventListener("install", function (event) {
  event.waitUntil(caches.open(VERSION).then(function (cache) { return cache.addAll(KEEP); })
    .then(function () { return self.skipWaiting(); }));
});

self.addEventListener("activate", function (event) {
  event.waitUntil(caches.keys().then(function (keys) {
    return Promise.all(keys.filter(function (k) { return k.indexOf("sco-") === 0 && k !== VERSION; })
      .map(function (k) { return caches.delete(k); }));
  }).then(function () { return self.clients.claim(); }));
});

self.addEventListener("fetch", function (event) {
  var req = event.request;
  if (req.method !== "GET") return;
  var url = new URL(req.url);
  if (url.origin !== self.location.origin) return;
  // The offline page's own style sheet and icons, when the network is gone.
  if (req.mode !== "navigate") {
    if (KEEP.indexOf(url.pathname + url.search) !== -1) {
      event.respondWith(fetch(req).catch(function () { return caches.match(req); }));
    }
    return;
  }
  if (/admin|download=|read=/.test(url.pathname + url.search)) return;   // the admin, file downloads and PDFs: as they are
  event.respondWith(fetch(req).catch(function () {
    return caches.match(OFFLINE).then(function (page) { return page || Response.error(); });
  }));
});
