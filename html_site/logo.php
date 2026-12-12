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
// A small copy (the logo shows at about 40 pixels; 256 stays sharp on any screen), not the 2 MB original.
$small = site_picture_small($path, 256);
// A new logo gets a new address (logo.php?v=…), so browsers may keep this one for a long time.
site_send_picture($small, site_picture_type($small), 'public, max-age=' . (isset($_GET['v']) ? '31536000, immutable' : '300'));
