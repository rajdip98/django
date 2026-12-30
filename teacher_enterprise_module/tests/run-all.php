<?php
/*
 * Runs the four test suites one after another and prints a short report.
 *   php tests/run-all.php            (needs the TM_TEST_DB_* variables, see test-helpers.php)
 *   php tests/run-all.php --report docs/TEST-REPORT-latest.txt   (also writes the report to a file)
 * Exit code 0 = every suite passed.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$suites = ['permission-tests.php' => 'Privacy, admin access, locks, access requests (tests 1–6)',
           'payment-tests.php' => 'Commission split, failed and duplicate payments, refunds (tests 8–10)',
           'wallet-tests.php' => 'Withdrawals, double spending, payouts, ledger (tests 11–13)',
           'security-tests.php' => 'Unauthorised calls, CSRF, XSS, SQL injection, audit log (tests 7 and 14)'];
$reportFile = tempnam(sys_get_temp_dir(), 'tmrep');
$started = microtime(true);
$allOk = true;
foreach (array_keys($suites) as $file) {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/' . $file) . ' 2>&1';
    $env = 'TM_TEST_REPORT=' . escapeshellarg($reportFile) . ' ';
    passthru($env . $cmd, $code);
    $allOk = $allOk && $code === 0;
}
$lines = array_filter(explode("\n", (string) file_get_contents($reportFile)));
@unlink($reportFile);
$out = ["", "Teacher Enterprise Module — test report", str_repeat('=', 60), 'Date (UTC): ' . gmdate('Y-m-d H:i'), 'PHP ' . PHP_VERSION, ''];
$totalPass = 0;
$totalFail = 0;
foreach ($lines as $l) {
    list($suite, $pass, $fail, $secs) = explode('|', $l);
    $totalPass += (int) $pass;
    $totalFail += (int) $fail;
    $out[] = sprintf('%-20s %4d passed %3d failed %6ss  %s', $suite, $pass, $fail, $secs, $suites[$suite . '.php'] ?? '');
}
$out[] = str_repeat('-', 60);
$out[] = sprintf('%-20s %4d passed %3d failed %6ss', 'TOTAL', $totalPass, $totalFail, round(microtime(true) - $started, 1));
$out[] = count($lines) === count($suites) && $allOk ? 'RESULT: ALL PASSED' : 'RESULT: FAILURES (see above)';
echo implode("\n", $out) . "\n";
$i = array_search('--report', $argv, true);
if ($i !== false && isset($argv[$i + 1])) {
    file_put_contents($argv[$i + 1], implode("\n", $out) . "\n");
}
exit(count($lines) === count($suites) && $allOk ? 0 : 1);
