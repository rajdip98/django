<?php
/*
 * The payment gateways' webhook. Razorpay (JSON) and PhonePe (payment-webhook.php?via=phonepe; JSON).
 *
 * Razorpay (Dashboard → Webhooks → this address, events payment_link.paid): Razorpay calls it when a
 * payment link is paid, so the exam or download unlocks even if the buyer closed the page before
 * coming back to the website. Nothing in the message itself is trusted: with the webhook secret set
 * its signature (X-Razorpay-Signature) must match, and either way the payment link it names is asked
 * about with Razorpay's API (pay-store.php: gw_webhook → gw_check_link) before anything is unlocked.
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
    echo "Razorpay and PhonePe send their payment messages to this address.\n";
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

$raw = (string) file_get_contents('php://input', false, null, 0, 1048576);
$signature = (string) ($_SERVER['HTTP_X_RAZORPAY_SIGNATURE'] ?? '');
$settings = contact_settings();
$dir = contact_storage_dir();
$secret = gw_keys($settings)['webhook'];
$signed = $secret !== '' && $signature !== '' && hash_equals(hash_hmac('sha256', $raw, $secret), $signature);
// Messages Razorpay signed are never held back; others may each cost a question to Razorpay's API.
if (!$signed && $dir && form_rate_limited($dir, 'payment-webhook', 120)) {
    http_response_code(429);
    echo "Too many messages. Please wait a little.\n";
    exit;
}
try {
    list($code, $text) = gw_webhook($settings, $raw, $signature);
} catch (Throwable $e) {
    error_log('Student Cart Online: payment webhook: ' . $e->getMessage());
    list($code, $text) = [503, 'The message could not be handled just now; Razorpay will send it again.'];
}
http_response_code($code);
echo $text, "\n";
