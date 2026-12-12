<?php
/*
 * The website's logo, as uploaded in the website admin (Settings → Logo). The picture is kept in
 * the private folder; this page shows it. Without an uploaded logo it shows the drawn cap.
 */
require __DIR__ . '/contact-storage.php';

$settings = contact_settings();
$path = site_logo_path($settings);
header('X-Content-Type-Options: nosniff');
if (!$path) {
    header('Content-Type: image/svg+xml');
    header('Cache-Control: no-cache');
    echo str_replace('<svg ', '<svg xmlns="http://www.w3.org/2000/svg" ', SITE_LOGO_SVG);
    exit;
}
// A small copy (the logo shows at about 40 pixels; 256 stays sharp on any screen), not the 2 MB original.
$small = site_picture_small($path, 256);
// A new logo gets a new address (logo.php?v=…), so browsers may keep the logo of that address for a long time;
// any other address is checked each time, so a changed logo shows at once (unchanged: "304 Not Modified").
$v = is_string($_GET['v'] ?? null) ? $_GET['v'] : '';
site_send_picture($small, site_picture_type($small),
    $v !== '' && hash_equals(substr(site_logo_name($settings), 0, 16), $v) ? 'public, max-age=31536000, immutable' : 'no-cache');
