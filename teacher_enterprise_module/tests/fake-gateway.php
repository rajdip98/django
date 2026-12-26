<?php
/*
 * A stand-in for the Razorpay, RazorpayX and PhonePe servers, used only by
 * the tests (php -S 127.0.0.1:PORT tests/fake-gateway.php). It answers the
 * few calls the module makes, so payment tests need no real accounts.
 * It never runs on a real site (tests/ is closed to the web by .htaccess).
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit;
}
header('Content-Type: application/json');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$in = json_decode((string) file_get_contents('php://input'), true) ?: [];
if ($path === '/v1/orders' && $_SERVER['REQUEST_METHOD'] === 'POST') {          // Razorpay: create order
    if (empty($_SERVER['PHP_AUTH_USER'])) {
        http_response_code(401);
        echo '{"error":{"description":"auth"}}';
        exit;
    }
    echo json_encode(['id' => 'order_' . bin2hex(random_bytes(7)), 'amount' => (int) ($in['amount'] ?? 0), 'currency' => 'INR', 'status' => 'created']);
    exit;
}
if ($path === '/v1/contacts' && $_SERVER['REQUEST_METHOD'] === 'POST') {         // RazorpayX: contact
    echo json_encode(['id' => 'cont_' . bin2hex(random_bytes(7))]);
    exit;
}
if ($path === '/v1/fund_accounts' && $_SERVER['REQUEST_METHOD'] === 'POST') {    // RazorpayX: fund account
    echo json_encode(['id' => 'fa_' . bin2hex(random_bytes(7)), 'account_type' => $in['account_type'] ?? '']);
    exit;
}
if ($path === '/v1/payouts' && $_SERVER['REQUEST_METHOD'] === 'POST') {          // RazorpayX: create payout
    echo json_encode(['id' => 'pout_' . bin2hex(random_bytes(7)), 'amount' => (int) ($in['amount'] ?? 0), 'status' => 'processing']);
    exit;
}
if ($path === '/pg/v1/pay' && $_SERVER['REQUEST_METHOD'] === 'POST') {          // PhonePe: start payment
    echo json_encode(['success' => true, 'code' => 'PAYMENT_INITIATED', 'data' => ['instrumentResponse' => ['redirectInfo' => ['url' => 'https://mercury.phonepe.com/transact/test']]]]);
    exit;
}
if (preg_match('#^/pg/v1/status/([^/]+)/([^/]+)$#', (string) $path, $m)) {      // PhonePe: status check
    echo json_encode(['success' => true, 'code' => 'PAYMENT_PENDING', 'data' => ['merchantTransactionId' => $m[2], 'state' => 'PENDING']]);
    exit;
}
http_response_code(404);
echo '{"error":"not found"}';
