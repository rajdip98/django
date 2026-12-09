<?php
/*
 * Instamojo's webhook: each payment request the website makes names this address, and Instamojo
 * calls it when the request is paid, so the exam or download unlocks even if the buyer closed the page
 * before coming back to the website. Nothing in the message itself is trusted: with the Private Salt
 * set its "mac" must match, and either way the payment request it names is asked about with
 * Instamojo's API (pay-store.php: gw_webhook → gw_check_link) before anything is unlocked.
 */
require __DIR__ . '/site-layout.php';

header('Content-Type: text/plain; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo "Instamojo sends its payment messages to this address.\n";
    exit;
}

$fields = array_filter($_POST, function ($v) { return is_string($v); });
$settings = contact_settings();
$dir = contact_storage_dir();
$salt = gw_keys($settings)['webhook'];
$signed = $salt !== '' && isset($fields['mac']) && hash_equals(gw_webhook_mac($fields, $salt), (string) $fields['mac']);
// Messages Instamojo signed are never held back; others may each cost a question to Instamojo's API.
if (!$signed && $dir && form_rate_limited($dir, 'payment-webhook', 120)) {
    http_response_code(429);
    echo "Too many messages. Please wait a little.\n";
    exit;
}
try {
    list($code, $text) = gw_webhook($settings, $fields);
} catch (Throwable $e) {
    error_log('Student Cart Online: payment webhook: ' . $e->getMessage());
    list($code, $text) = [503, 'The message could not be handled just now; Instamojo will send it again.'];
}
http_response_code($code);
echo $text, "\n";
