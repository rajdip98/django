<?php
/*
 * PhonePe, the second online payment gateway (an add-on of its own: Administrator → Add-ons → Online
 * payment (PhonePe)). It works like Instamojo (pay-store.php): the website makes a PhonePe payment for
 * the order (PhonePe Payment Gateway, Standard Checkout v2) and sends the buyer to PhonePe's page
 * (UPI, cards, net banking). PhonePe sends the buyer back to order.php and also tells
 * payment-webhook.php?via=phonepe. Either way the website then asks PhonePe's order status API, with
 * the app's keys, whether that payment was completed and for how much: what a browser or a webhook
 * brings is never trusted on its own.
 *
 *   Keys        Client ID, Client Secret and Client Version (PhonePe Business dashboard → Developer
 *               Settings → API Keys), and the mode: 'test' (PhonePe's sandbox, no real money) or 'live'.
 *   Webhook     a username and password the admin chooses and types in the PhonePe dashboard too;
 *               PhonePe sends SHA-256 of "username:password" with each message.
 *   Order id    each payment has a merchant order id of its own: the order's id, "-", and a short
 *               stamp (a new one for each new payment page), so it names the order it pays for.
 *
 * Loaded by pay-store.php. Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

const PP_PAGE_SECONDS = 3600;                     // a PhonePe payment page can be paid for an hour (PhonePe's longest)
const PP_SECONDS = 30;                            // the longest a request to PhonePe may take

function pp_keys($settings) {
    return [
        'id' => trim((string) ($settings['pp_client_id'] ?? '')),
        'secret' => trim((string) ($settings['pp_client_secret'] ?? '')),
        'version' => trim((string) ($settings['pp_client_version'] ?? '1')),
        'hook_user' => trim((string) ($settings['pp_hook_user'] ?? '')),
        'hook_pass' => (string) ($settings['pp_hook_pass'] ?? ''),
    ];
}

function pp_valid_client_id($id) {
    return (bool) preg_match('/^[A-Za-z0-9_\-]{6,80}$/', (string) $id);
}

function pp_mode($settings) {
    return ($settings['pp_mode'] ?? 'test') === 'live' ? 'live' : 'test';
}

/* [where the access token is asked for, where the payment API is] for this mode (PHONEPE_URL, when set: the tests' stand-in). */
function pp_urls($settings) {
    if (defined('PHONEPE_URL')) {
        return [PHONEPE_URL . '/v1/oauth/token', PHONEPE_URL];
    }
    return pp_mode($settings) === 'live'
        ? ['https://api.phonepe.com/apis/identity-manager/v1/oauth/token', 'https://api.phonepe.com/apis/pg']
        : ['https://api-preprod.phonepe.com/apis/pg-sandbox/v1/oauth/token', 'https://api-preprod.phonepe.com/apis/pg-sandbox'];
}

/* [ready, why not]: the add-on is on, the keys are set, and the server can call PhonePe. */
function pp_ready($settings) {
    if (!site_addon('phonepe', $settings)) {
        return [false, 'PhonePe payment is turned off (Administrator → Add-ons).'];
    }
    $k = pp_keys($settings);
    if (!pp_valid_client_id($k['id']) || $k['secret'] === '') {
        return [false, 'The PhonePe Client ID and Client Secret are not set (Shop → PhonePe payment).'];
    }
    if (!function_exists('curl_init')) {
        return [false, 'This server’s PHP has no curl, which online payment needs (cPanel → Select PHP Version → Extensions).'];
    }
    return [true, ''];
}

function pp_on($settings) {
    return pp_ready($settings)[0];
}

/* PhonePe's answer in words. */
function pp_said($data) {
    if (!is_array($data)) {
        return '';
    }
    foreach (['message', 'error_description', 'errorMessage', 'code', 'error'] as $k) {
        if (isset($data[$k]) && is_string($data[$k]) && $data[$k] !== '') {
            return form_one_line($data[$k], 300);
        }
    }
    return '';
}

/*
 * An access token for PhonePe's API ("client credentials"), kept in the private storage folder until a
 * minute before it runs out. Returns [token, problem].
 */
function pp_token($settings, $fresh = false) {
    $k = pp_keys($settings);
    list($tokenUrl) = pp_urls($settings);
    $dir = contact_storage_dir();
    $file = $dir ? $dir . '/phonepe-token.json' : '';
    $key = hash('sha256', $tokenUrl . '|' . $k['id'] . '|' . $k['secret'] . '|' . $k['version']);
    if (!$fresh && $file !== '' && is_file($file)) {
        $saved = json_decode((string) @file_get_contents($file), true);
        if (is_array($saved) && ($saved['key'] ?? '') === $key && (int) ($saved['until'] ?? 0) > time() + 60 && is_string($saved['token'] ?? null)) {
            return [$saved['token'], ''];
        }
    }
    list($status, $data, , , $curlError) = ai_http('POST', $tokenUrl, ['Accept: application/json', 'Content-Type: application/x-www-form-urlencoded'],
        http_build_query(['client_id' => $k['id'], 'client_version' => $k['version'] !== '' ? $k['version'] : '1',
                          'client_secret' => $k['secret'], 'grant_type' => 'client_credentials']), PP_SECONDS);
    if ($curlError !== '') {
        return ['', 'PhonePe could not be reached (' . $curlError . '). Please try again in a minute.'];
    }
    $token = is_array($data) ? (string) ($data['access_token'] ?? '') : '';
    if ($status !== 200 || $token === '') {
        $said = pp_said($data);
        return ['', 'PhonePe did not accept the keys' . ($said !== '' ? ' (' . $said . ')' : '') . '. Check the Client ID, Client Secret, Client Version and the mode (test or live).'];
    }
    $until = (int) ($data['expires_at'] ?? 0);
    if ($until < time()) {
        $until = time() + max(60, (int) ($data['expires_in'] ?? 3600));
    }
    if ($file !== '') {
        @file_put_contents($file, json_encode(['key' => $key, 'token' => $token, 'until' => $until]), LOCK_EX);
        @chmod($file, 0600);
    }
    return [$token, ''];
}

/* One request to PhonePe's payment API ($json: the body, sent as JSON). Returns [HTTP status (0: not reached), answer, problem]. */
function pp_api($settings, $method, $path, $json = null) {
    $k = pp_keys($settings);
    if ($k['id'] === '' || $k['secret'] === '') {
        return [0, null, 'The PhonePe keys are not set.'];
    }
    if (!function_exists('curl_init')) {
        return [0, null, 'This server’s PHP has no curl.'];
    }
    list(, $base) = pp_urls($settings);
    foreach ([false, true] as $fresh) {
        list($token, $problem) = pp_token($settings, $fresh);
        if ($token === '') {
            return [0, null, $problem];
        }
        list($status, $data, , , $curlError) = ai_http($method, $base . $path,
            ['Accept: application/json', 'Content-Type: application/json', 'Authorization: O-Bearer ' . $token],
            $json === null ? null : json_encode($json), PP_SECONDS);
        if ($curlError !== '') {
            return [0, null, 'PhonePe could not be reached (' . $curlError . '). Please try again in a minute.'];
        }
        if ($status !== 401) {
            break;
        }
    }
    if ($status >= 200 && $status < 300 && is_array($data)) {
        return [$status, $data, ''];
    }
    $said = pp_said($data);
    if ($status === 401 || $status === 403) {
        return [$status, $data, 'PhonePe did not accept the keys' . ($said !== '' ? ' (' . $said . ')' : '') . '.'];
    }
    return [$status, $data, 'PhonePe said: ' . ($said !== '' ? $said : 'error ' . $status) . '.'];
}

/* The admin's "Test the keys": asks PhonePe for an access token (changes nothing). */
function pp_test($settings) {
    $k = pp_keys($settings);
    if (!pp_valid_client_id($k['id'])) {
        return [false, 'The Client ID does not look right (PhonePe Business dashboard → Developer Settings → API Keys).'];
    }
    if ($k['secret'] === '') {
        return [false, 'Paste the Client Secret too.'];
    }
    list($token, $problem) = pp_token($settings, true);
    if ($token !== '') {
        return [true, 'The PhonePe keys work (' . (pp_mode($settings) === 'live' ? 'LIVE mode: buyers pay real money' : 'TEST mode: no real money moves') . ').'];
    }
    return [false, $problem];
}

/* A new merchant order id for this order: its id, "-", and a stamp (letters and digits). */
function pp_new_merchant_order_id($orderId) {
    return $orderId . '-' . base_convert((string) time(), 10, 36) . bin2hex(random_bytes(2));
}

function pp_valid_merchant_order_id($id) {
    return (bool) preg_match('/^[a-f0-9]{24}-[a-z0-9]{4,20}$/', (string) $id);
}

/* The order a merchant order id was made for. */
function pp_order_of($merchantOrderId) {
    return pp_valid_merchant_order_id($merchantOrderId) ? shop_order(substr($merchantOrderId, 0, 24)) : null;
}

/*
 * PhonePe's page where the buyer pays this order. A page made before is used again while PhonePe says it
 * is still waiting for the same amount and it has 5 minutes left; otherwise a new payment is made.
 * Returns [url, problem]; url 'paid' when the earlier payment turns out to be paid already.
 */
function pp_link_for($settings, $order) {
    list($ok, $why) = pp_ready($settings);
    if (!$ok) {
        return ['', $why];
    }
    if ($order['status'] !== 'awaiting_payment') {
        return ['', 'This order is ' . strtolower(SHOP_STATUSES[$order['status']]) . '.'];
    }
    if ($order['gw_via'] === 'phonepe' && pp_valid_merchant_order_id($order['gw_link'])) {
        $check = pp_check($settings, $order);
        if ($check[0] === 'paid') {
            return ['paid', ''];
        }
        if ($check[0] === 'open' && $order['gw_until'] > time() + 300 && $order['amount_paise'] === (int) ($check[2] ?? -1)
            && preg_match('#^https://#', $order['gw_url'])) {
            return [$order['gw_url'], ''];
        }
    }
    $merchantOrderId = pp_new_merchant_order_id($order['id']);
    list($status, $data, $error) = pp_api($settings, 'POST', '/checkout/v2/pay', [
        'merchantOrderId' => $merchantOrderId,
        'amount' => (int) $order['amount_paise'],
        'expireAfter' => PP_PAGE_SECONDS,
        'metaInfo' => ['udf1' => shop_order_code($order['id']), 'udf2' => text_cut($order['product_title'], 200)],
        'paymentFlow' => [
            'type' => 'PG_CHECKOUT',
            'message' => text_cut('Order ' . shop_order_code($order['id']) . ': ' . $order['product_title'], 100),
            'merchantUrls' => ['redirectUrl' => shop_site_url('order.php?id=' . $order['id'] . '&pp=' . $merchantOrderId)],
        ],
    ]);
    $url = is_array($data) ? (string) ($data['redirectUrl'] ?? '') : '';
    if ($status < 200 || $status >= 300 || !preg_match('#^https://#', $url)) {
        return ['', 'Online payment could not be started. ' . ($error !== '' ? $error : 'PhonePe gave no payment page.')];
    }
    db_update('site_orders', ['gw_via' => 'phonepe', 'gw_link' => $merchantOrderId, 'gw_url' => strlen($url) <= 255 ? $url : '',
                              'gw_until' => time() + PP_PAGE_SECONDS], ['id' => $order['id']]);
    return [$url, ''];
}

/*
 * Asks PhonePe whether the order's payment ($merchantOrderId: the one the buyer came back from or the
 * webhook named; else the order's own) was completed, and unlocks the order when it was
 * (pay-store.php: pay_online_paid). The merchant order id must belong to this order.
 * Returns ['paid' | 'open' | 'failed' | 'error', message] (with 'open': and the amount, in paise, of that payment).
 */
function pp_check($settings, $order, $merchantOrderId = '') {
    $merchantOrderId = $merchantOrderId !== '' ? $merchantOrderId : ($order['gw_via'] === 'phonepe' ? $order['gw_link'] : '');
    if (!pp_valid_merchant_order_id($merchantOrderId) || substr($merchantOrderId, 0, 24) !== $order['id']) {
        return ['error', 'No PhonePe payment was started for this order.'];
    }
    if (in_array($order['status'], ['approved', 'refunded'], true) && $order['pay_method'] === 'online' && $order['gw_link'] === $merchantOrderId) {
        return ['paid', 'This order is paid.'];
    }
    list($status, $data, $error) = pp_api($settings, 'GET', '/checkout/v2/order/' . rawurlencode($merchantOrderId) . '/status?details=false');
    if ($status !== 200) {
        return ['error', $error !== '' ? $error : 'PhonePe could not say how the payment went.'];
    }
    $state = strtoupper((string) ($data['state'] ?? ''));
    if ($state !== 'COMPLETED') {
        if (in_array($order['status'], ['approved', 'refunded'], true)) {
            return ['paid', 'This order is paid.'];
        }
        return $state === 'FAILED' ? ['failed', 'The PhonePe payment did not go through. You can try again.']
                                   : ['open', 'The online payment is not finished yet.', (int) ($data['amount'] ?? -1)];
    }
    $txn = '';
    $paid = (int) ($data['amount'] ?? -1);
    foreach (array_slice((array) ($data['paymentDetails'] ?? []), 0, 10) as $p) {
        if (is_array($p) && strtoupper((string) ($p['state'] ?? '')) === 'COMPLETED') {
            $txn = (string) ($p['transactionId'] ?? '');
            $paid = (int) ($p['amount'] ?? $paid);
            break;
        }
    }
    if (!preg_match('/^[A-Za-z0-9_\-]{6,40}$/', $txn)) {
        $txn = preg_match('/^[A-Za-z0-9_\-]{6,40}$/', (string) ($data['orderId'] ?? '')) ? (string) $data['orderId'] : '';
    }
    if ($txn === '') {
        return ['error', 'PhonePe says it was paid but gave no transaction. Please contact us.'];
    }
    return pay_online_paid($settings, $order, 'phonepe', $merchantOrderId, $txn, $paid);
}

/* Orders whose buyer went to PhonePe in the last day but which are not unlocked yet: asks PhonePe about each. */
function pp_sync_open($settings, $max = 10) {
    if (!pp_on($settings)) {
        return 0;
    }
    $rows = db_all("SELECT * FROM site_orders WHERE status IN ('awaiting_payment', 'submitted') AND gw_via = 'phonepe' AND gw_link <> '' AND gw_until > ? " .
                   'ORDER BY created_at DESC LIMIT ' . (int) $max, [time() - 86400]);
    $paid = 0;
    foreach ($rows as $r) {
        list($state) = pp_check($settings, shop_order_from_row($r));
        $paid += $state === 'paid' ? 1 : 0;
    }
    return $paid;
}

/* Whether a webhook's Authorization header is SHA-256 of "username:password" (when the admin set them). */
function pp_webhook_auth_ok($settings, $header) {
    $k = pp_keys($settings);
    if ($k['hook_user'] === '' || $k['hook_pass'] === '') {
        return null;                                       // not set: the message is still only a hint
    }
    $given = strtolower(preg_replace('/^(sha256\s*)/i', '', trim((string) $header)));
    return hash_equals(hash('sha256', $k['hook_user'] . ':' . $k['hook_pass']), $given);
}

/*
 * A message from PhonePe (payment-webhook.php?via=phonepe; JSON). With a username and password set its
 * Authorization must match; either way the order it names is asked about with PhonePe's API before
 * anything changes. Refund messages make the website ask how that refund is going. Returns [HTTP status, text].
 */
function pp_webhook($settings, $header, $raw) {
    if (!pp_on($settings)) {
        return [503, 'PhonePe payment is turned off.'];
    }
    if (pp_webhook_auth_ok($settings, $header) === false) {
        return [401, 'The Authorization does not match the webhook username and password.'];
    }
    $msg = json_decode((string) $raw, true);
    $payload = is_array($msg['payload'] ?? null) ? $msg['payload'] : (is_array($msg) ? $msg : []);
    $event = strtolower((string) ($msg['event'] ?? $msg['type'] ?? ''));
    $refundId = (string) ($payload['merchantRefundId'] ?? '');
    if ($refundId !== '' || strpos($event, 'refund') !== false) {
        $row = $refundId !== '' ? db_one("SELECT * FROM site_refunds WHERE gw_via = 'phonepe' AND gw_refund = ?", [$refundId]) : null;
        if (!$row) {
            return [200, 'Not a refund of this website.'];
        }
        $state = refund_poll($settings, refund_from_row($row));
        return [200, 'refund: ' . ($state !== '' ? $state : 'unknown')];
    }
    $merchantOrderId = (string) ($payload['merchantOrderId'] ?? '');
    $order = pp_order_of($merchantOrderId);
    if (!$order) {
        return [200, 'Not an order of this website.'];
    }
    list($state, $message) = pp_check($settings, $order, $merchantOrderId);
    return [200, $state . ': ' . $message];
}

/* Gives a PhonePe payment back to the buyer's account. Returns [ok, the refund's id (ours) or problem]. */
function pp_refund($settings, $order, $merchantOrderId, $paise) {
    if (!pp_on($settings)) {
        return [false, pp_ready($settings)[1]];
    }
    if (!pp_valid_merchant_order_id($merchantOrderId)) {
        return [false, 'There is no PhonePe payment to refund.'];
    }
    $refundId = 'rf-' . substr($merchantOrderId, 0, 24) . '-' . base_convert((string) time(), 10, 36) . bin2hex(random_bytes(2));
    list($status, $data, $error) = pp_api($settings, 'POST', '/payments/v2/refund', [
        'merchantRefundId' => $refundId, 'originalMerchantOrderId' => $merchantOrderId, 'amount' => (int) $paise,
    ]);
    $state = strtoupper((string) ($data['state'] ?? ''));
    if ($status < 200 || $status >= 300 || $state === 'FAILED') {
        return [false, 'The refund was not made. ' . ($error !== '' ? $error : 'PhonePe refused it.')];
    }
    return [true, $refundId];
}

/* How a PhonePe refund is going: 'pending', 'done' or 'failed' ('' when PhonePe could not say). */
function pp_refund_state($settings, $refundId) {
    if (!pp_on($settings) || !preg_match('/^rf-[a-f0-9]{24}-[a-z0-9]{4,20}$/', (string) $refundId)) {
        return '';
    }
    list($status, $data) = pp_api($settings, 'GET', '/payments/v2/refund/' . rawurlencode($refundId) . '/status');
    if ($status !== 200 || !is_array($data)) {
        return '';
    }
    $state = strtoupper((string) ($data['state'] ?? ''));
    return $state === 'COMPLETED' ? 'done' : ($state === 'FAILED' ? 'failed' : 'pending');
}
