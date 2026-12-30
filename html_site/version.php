<?php
/*
 * Live updates: tells open pages and the app which version of the website is the newest
 * ({"v": "…"}, contact-storage.php site_rev()). assets/site.js asks now and then; when the answer
 * differs from the version the page was made with, the page offers "Refresh" (or reloads by itself
 * when the visitor comes back to it and has typed nothing). It reads two small files: no database.
 */
require __DIR__ . '/contact-storage.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
if (!in_array($_SERVER['REQUEST_METHOD'] ?? 'GET', ['GET', 'HEAD'], true)) {
    http_response_code(405);
    header('Allow: GET, HEAD');
    exit;
}
echo json_encode(['v' => site_rev()]);
