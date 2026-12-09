<?php
/*
 * The payment gateways' webhook. Instamojo (a form) and PhonePe (payment-webhook.php?via=phonepe; JSON).
 *
 * Instamojo: each payment request the website makes names this address, and Instamojo
 * calls it when the request is paid, so the exam or download unlocks even if the buyer closed the page
 * before coming back to the website. Nothing in the message itself is trusted: with the Private Salt
 * set its "mac" must match, and either way the payment request it names is asked about with
 * Instamojo's API (pay-store.php: gw_webhook → gw_check_link) before anything is unlocked.
 * PhonePe: set this address (with ?via=phonepe) and a username and password in the PhonePe dashboard;
 * the order it names is asked about with PhonePe's API (phonepe-store.php: pp_webhook → pp_check).
 */
require __DIR__ . '/site-layout.php';

header('Content-Type: text/plain; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('X-Robots-Tag: noindex, nofollow');
header('Cache-Control: no-store');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    http_response_code(405);
    echo "Instamojo and PhonePe send their payment messages to this address.\n";
    exit;
}

if (($_GET['via'] ?? '') === 'phonepe') {
    $settings = contact_settings();
    $dir = contact_storage_dir();
    $raw = (string) file_get_contents('php://input', false, null, 0, 65536);
    $auth = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
    $signed = pp_webhook_auth_ok($settings, $auth) === true;
    if (!$signed && $dir && form_rate_limited($dir, 'payment-webhook', 120)) {
        http_response_code(429);
        echo "Too many messages. Please wait a little.\n";
        exit;
    }
    try {
        list($code, $text) = pp_webhook($settings, $auth, $raw);
    } catch (Throwable $e) {
        error_log('Student Cart Online: PhonePe webhook: ' . $e->getMessage());
        list($code, $text) = [503, 'The message could not be handled just now; PhonePe will send it again.'];
    }
    http_response_code($code);
    echo $text, "\n";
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
