<?php
/*
 * The website's logo, as uploaded in the website admin (Settings → Logo). The picture is kept in
 * the private folder; this page shows it. Without an uploaded logo it shows the drawn cap.
 */
require __DIR__ . '/contact-storage.php';

$path = site_logo_path(contact_settings());
header('X-Content-Type-Options: nosniff');
if (!$path) {
    header('Content-Type: image/svg+xml');
    header('Cache-Control: public, max-age=300');
    echo str_replace('<svg ', '<svg xmlns="http://www.w3.org/2000/svg" ', SITE_LOGO_SVG);
    exit;
}
header('Content-Type: ' . site_picture_type($path));
header('Content-Length: ' . filesize($path));
// A new logo gets a new address (logo.php?v=…), so browsers may keep this one for a long time.
header('Cache-Control: public, max-age=' . (isset($_GET['v']) ? 31536000 : 300));
readfile($path);
