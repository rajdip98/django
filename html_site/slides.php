<?php
/*
 * The home page's sliders (slides-store.php):
 *   slides.php           JSON: {"hero": [...], "features": [...]} for the home page (index.html, assets/site.js)
 *   slides.php?img=<id>  a published slide's picture
 */

require __DIR__ . '/contact-storage.php';
require_once __DIR__ . '/slides-store.php';

header('X-Content-Type-Options: nosniff');
try {
    if (isset($_GET['img'])) {
        $s = slide_get((string) $_GET['img']);
        shop_send_image($s && $s['published'] && $s['image'] !== '' ? shop_path('slides', $s['image']) : null, 1600, 'public, max-age=3600');
    }
    $out = slides_public(contact_settings());
} catch (DbUnavailable | PDOException $e) {
    if (isset($_GET['img'])) {
        http_response_code(404);
        exit;
    }
    $out = ['hero' => [], 'features' => []];       // the home page keeps its own slide and cards
}
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: public, max-age=120');
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
