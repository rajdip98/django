<?php
/*
 * The home page's sliders (slides-store.php):
 *   slides.php           JSON: {"hero": [...], "features": [...], "managed": …} for the home page (index.html, assets/site.js)
 *   slides.php?img=<id>  a published slide's picture
 */

require __DIR__ . '/contact-storage.php';
require_once __DIR__ . '/slides-store.php';

header('X-Content-Type-Options: nosniff');
try {
    if (isset($_GET['img'])) {
        $s = is_string($_GET['img']) ? slide_get($_GET['img']) : null;
        shop_send_image($s && $s['published'] && $s['image'] !== '' ? shop_path('slides', $s['image']) : null, 1600, shop_pic_cache($s ? $s['image'] : ''));
    }
    $out = slides_public(contact_settings());
} catch (DbUnavailable | PDOException $e) {
    if (isset($_GET['img'])) {
        http_response_code(404);
        exit;
    }
    $out = ['hero' => [], 'features' => [], 'managed' => false];   // the home page keeps its own slide and cards
}
// The browser checks every time (what the admin changes shows at once); an unchanged list is answered "304 Not Modified".
$json = json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
$etag = '"' . substr(sha1($json), 0, 20) . '"';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache');
header('ETag: ' . $etag);
if (in_array($etag, array_map('trim', explode(',', (string) ($_SERVER['HTTP_IF_NONE_MATCH'] ?? ''))), true)) {
    http_response_code(304);
    exit;
}
echo $json;
