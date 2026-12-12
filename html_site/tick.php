<?php
/*
 * Starts the website's automatic jobs (the AI automation, auto-store.php, and the automatic
 * transaction check, refund-store.php) in a request of their own. The browser asks for it quietly
 * after a page has finished loading (assets/site.js), so no visitor's page ever waits for the jobs:
 * before, they ran at the end of the visitor's own page, and on some hostings that page then kept
 * loading until the jobs were done (up to a minute or more).
 * Each job still runs only when it is on and due (at most every few minutes), and only one round at
 * a time, however often this is asked for. It answers at once with "204 No Content".
 */
require __DIR__ . '/site-layout.php';
$GLOBALS['SITE_REV_WATCH'] = true;   // jobs that publish something: open pages and the app update (contact-storage.php)

header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}
http_response_code(204);
ob_start();                                   // nothing is sent, so the answer can be closed before the jobs run
auto_maybe_tick();
ac_maybe_tick();
