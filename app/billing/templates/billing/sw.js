// Bills are never cached: they must come from the server. This only shows a
// clear message when the server cannot be reached.
self.addEventListener('fetch', event => {
  if (event.request.mode !== 'navigate') return;
  event.respondWith(fetch(event.request).catch(() => new Response(
    '<!doctype html><meta name="viewport" content="width=device-width"><title>Not connected</title>' +
    '<body style="font:18px system-ui;padding:2rem"><h1>Cannot reach the billing server</h1>' +
    '<p>Check your connection, then try again. Saved bills are safe.</p>' +
    '<button onclick="location.reload()" style="font:inherit;padding:.6rem 1rem">Try again</button>',
    {status: 503, headers: {'Content-Type': 'text/html; charset=utf-8'}})));
});
