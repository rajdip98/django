<?php
/*
 * Security tests — every API action against every role, CSRF, XSS, SQL
 * injection, sign-in limits, sessions, headers, and the audit trail
 * (required tests 7 and 14).
 * Run: php tests/security-tests.php   (see tests/test-helpers.php)
 */
declare(strict_types=1);
require __DIR__ . '/test-helpers.php';
t_setup('security-tests');
t_load_apis();

$admin = t_admin();
$A = t_teacher('Teacher A', 'a@example.test');
$B = t_teacher('Teacher B', 'b@example.test');
$P = t_teacher('Teacher Pending', 'p@example.test', 'pending');
$S = t_student('Student S', 's@example.test');
$bankA = t_bank($A, 'A bank', 2);
$bankB = t_bank($B, 'B secret bank', 2);
$examA = t_exam($A, 'A exam', $bankA['question_ids']);

$anon = new TmClient('visitor');
$cs = new TmClient('student');
$ca = new TmClient('teacher A');
$cb = new TmClient('teacher B');
$cp = new TmClient('pending teacher');
$cadm = new TmClient('admin');
$anon->get('index.php');
t_ok($cs->login('student', 's@example.test', TM_TEST_PASSWORD), 'student signs in');
t_ok($ca->login('teacher', 'a@example.test', TM_TEST_PASSWORD), 'teacher A signs in');
t_ok($cb->login('teacher', 'b@example.test', TM_TEST_PASSWORD), 'teacher B signs in');
t_ok($cp->login('teacher', 'p@example.test', TM_TEST_PASSWORD), 'a pending teacher can sign in (to see the waiting message)');
t_ok($cadm->login('admin', TM_TEST_ADMIN_EMAIL, TM_TEST_ADMIN_PASSWORD), 'admin signs in');

/* ---------------------------------------------------------------- 7 */
t_section('Test 7 — Unauthorised API calls are rejected (every action, every role)');
$files = ['admin-api.php' => 'tm_admin_routes', 'exam-api.php' => 'tm_exam_routes', 'payment-api.php' => 'tm_payment_routes', 'permission-api.php' => 'tm_permission_routes',
          'question-api.php' => 'tm_question_routes', 'teacher-api.php' => 'tm_teacher_routes', 'wallet-api.php' => 'tm_wallet_routes', 'withdrawal-api.php' => 'tm_withdrawal_routes'];
$checked = 0;
$wrong = [];
foreach ($files as $file => $fn) {
    foreach ($fn() as $action => $route) {
        $method = $route['method'] ?? 'POST';
        if (!empty($route['public'])) {
            continue;   // gateway notifications: checked by signature in payment-tests.php
        }
        $roles = $route['roles'] ?? [];
        $expect = ['visitor' => 401, 'student' => in_array('student', $roles, true) ? null : 403, 'teacher A' => in_array('teacher', $roles, true) ? null : 403,
                   'admin' => in_array('admin', $roles, true) ? null : 403, 'pending teacher' => in_array('teacher', $roles, true) && empty($route['pending']) ? 403 : (in_array('teacher', $roles, true) ? null : 403)];
        foreach ([$anon, $cs, $ca, $cadm, $cp] as $client) {
            if ($expect[$client->name] === null) {
                continue;
            }
            $r = $client->api($file, $action, ['id' => 1, 'teacher_id' => (int) $A['id'], 'bank_id' => $bankA['id'], 'exam_id' => $examA], $method);
            $checked++;
            if ($r['status'] !== $expect[$client->name]) {
                $wrong[] = "$file $action as {$client->name}: {$r['status']} (expected {$expect[$client->name]})";
            }
        }
    }
}
t_ok($checked > 250, "$checked unauthorised calls were tried");
t_eq([], $wrong, 'every one was refused with 401 (not signed in) or 403 (wrong role)');
$r = $anon->api('question-api.php', 'no_such_action', []);
t_eq(404, $r['status'], 'an unknown action → 404');
$r = $ca->request('GET', 'api/question-api.php', ['query' => ['action' => 'bank_create', 'title' => 'via GET'], 'accept_json' => true]);
t_eq(405, $r['status'], 'a changing action sent as GET → 405 (no changes through links)');
$r = $anon->request('GET', 'api/question-api.php', ['query' => ['action' => 'banks'], 'headers' => ['Authorization: Bearer made-up-token'], 'accept_json' => true]);
t_eq(401, $r['status'], 'a made-up API token → 401');
foreach (['admin/index.php', 'admin/wallet-management.php', 'teacher/my-wallet.php', 'student/index.php'] as $page) {
    $r = $anon->get($page);
    t_ok($r['status'] === 303 && strpos($r['location'], 'index.php') !== false, "a visitor opening $page is sent to sign in");
}
t_eq(403, $cs->get('admin/withdrawal-requests.php')['status'], 'a student cannot open admin pages');
t_eq(403, $ca->get('admin/audit-logs.php')['status'], 'a teacher cannot open admin pages');
t_eq(403, $cadm->get('teacher/withdraw.php')['status'], 'the admin is not a teacher (no wallet of their own)');
foreach (['includes/helpers.php', 'includes/wallet-engine.php', 'includes/auth.php', 'config/config.example.php', 'tests/test-helpers.php', 'tests/fake-gateway.php'] as $f) {
    $r = $anon->get($f);
    t_ok((in_array($r['status'], [403, 404], true) || trim($r['body']) === '') && strpos($r['body'], 'Fatal') === false && strpos($r['body'], '<?php') === false,
        "opening $f directly shows nothing ({$r['status']}, " . strlen(trim($r['body'])) . ' bytes)');
}

t_section('Suspended and pending teachers');
$r = $cp->api('question-api.php', 'banks', [], 'GET');
t_eq(403, $r['status'], 'a pending teacher cannot use the vault');
$r = $cp->api('teacher-api.php', 'update_profile', ['name' => 'Pending Teacher', 'status' => 'active']);
t_eq(200, $r['status'], 'a pending teacher may fill in their profile…');
t_eq('pending', tm_val('SELECT status FROM tm_teacher_profiles WHERE id = ?', [$P['id']]), '…but cannot make themselves active (extra fields are ignored)');
$r = $cadm->api('teacher-api.php', 'set_status', ['id' => (int) $B['id'], 'status' => 'suspended', 'note' => 'Investigation']);
t_eq(200, $r['status'], 'the admin suspends teacher B');
$r = $cb->api('question-api.php', 'banks', [], 'GET');
t_ok(in_array($r['status'], [401, 403], true), 'B\'s open session stops working at once (' . $r['status'] . ')');
$c2 = new TmClient('teacher B again');
t_ok(!$c2->login('teacher', 'b@example.test', TM_TEST_PASSWORD), 'a suspended teacher cannot sign in');
$cadm->api('teacher-api.php', 'set_status', ['id' => (int) $B['id'], 'status' => 'active']);
t_ok($cb->login('teacher', 'b@example.test', TM_TEST_PASSWORD), 'once active again, B can sign in');

t_section('CSRF and same-origin checks');
$r = $ca->request('POST', 'api/question-api.php', ['json' => ['action' => 'bank_create', 'title' => 'No token']]);
t_eq(403, $r['status'], 'a change without the CSRF token is refused');
$r = $ca->request('POST', 'api/question-api.php', ['json' => ['action' => 'bank_create', 'title' => 'Wrong token'], 'headers' => ['X-CSRF-Token: ' . str_repeat('a', 64)]]);
t_eq(403, $r['status'], 'a wrong CSRF token is refused');
$r = $ca->request('POST', 'api/question-api.php', ['json' => ['action' => 'bank_create', 'title' => 'Other site'], 'headers' => ['X-CSRF-Token: ' . $ca->csrf, 'Origin: https://evil.example']]);
t_eq(403, $r['status'], 'a request from another website is refused even with a token');
$r = $cb->request('POST', 'api/question-api.php', ['json' => ['action' => 'bank_create', 'title' => 'Token of A'], 'headers' => ['X-CSRF-Token: ' . $ca->csrf]]);
t_eq(403, $r['status'], 'one user\'s token does not work in another user\'s session');
t_eq(0, (int) tm_val("SELECT COUNT(*) FROM tm_question_banks WHERE title IN ('No token','Wrong token','Other site','Token of A')"), 'none of those created anything');
$r = $ca->form('question-api.php', 'bank_create', ['title' => 'Open redirect test'], 'https://evil.example/steal');
t_ok($r['status'] === 303 && strpos($r['location'], 'evil.example') === false, 'a form cannot send the user to another website after saving');

t_section('Cross-site scripting (XSS)');
$evilTitle = '<script>alert("x")</script>Bank';
$evilQ = '<img src=x onerror=alert(1)> What is 2+2?';
$r = $ca->api('question-api.php', 'bank_create', ['title' => $evilTitle, 'subject' => '"><svg onload=alert(1)>']);
$evilBank = (int) ($r['json']['data']['id'] ?? 0);
t_ok($evilBank > 0, 'a bank with HTML in its title is saved as plain text');
$r = $ca->api('question-api.php', 'question_create', ['bank_id' => $evilBank, 'qtype' => 'mcq', 'question_text' => $evilQ, 'options' => ['<b>4</b>', '5'], 'correct_answer' => 'A']);
t_eq(200, $r['status'], 'a question with HTML is saved');
$pages = [[$ca, 'teacher/question-vault.php', ['bank' => $evilBank]], [$ca, 'teacher/question-vault.php', []], [$cadm, 'admin/question-vault.php', ['bank' => $evilBank]],
          [$cadm, 'admin/question-approval.php', []], [$cadm, 'admin/audit-logs.php', []]];
foreach ($pages as $pg) {
    $body = $pg[0]->get($pg[1], $pg[2])['body'];
    t_ok(strpos($body, '<script>alert') === false && strpos($body, '<img src=x') === false && strpos($body, '<svg onload') === false, "no raw HTML from users on {$pg[1]}");
}
$body = $cadm->get('admin/question-vault.php', ['bank' => $evilBank])['body'];
t_ok(strpos($body, '&lt;script&gt;alert') !== false, 'the title is shown escaped (&lt;script&gt;)');
$r = $ca->get('admin/../teacher/index.php');
$hdr = $ca->get('teacher/index.php')['headers'];
t_ok(stripos($hdr, "Content-Security-Policy: default-src 'self'; script-src 'self'") !== false && stripos($hdr, 'unsafe-inline') === false, 'pages send a strict Content-Security-Policy (no inline scripts)');
t_ok(stripos($hdr, 'X-Frame-Options: DENY') !== false && stripos($hdr, 'X-Content-Type-Options: nosniff') !== false, 'pages cannot be framed; no MIME sniffing');
$hdr = $ca->api('question-api.php', 'banks', [], 'GET')['headers'];
t_ok(stripos($hdr, 'Content-Type: application/json') !== false && stripos($hdr, "default-src 'none'") !== false, 'API answers are JSON with a locked-down policy');

t_section('SQL injection');
foreach (["' OR 1=1 -- ", '" OR ""="', "1; DROP TABLE tm_wallets; --", "%' UNION SELECT password_hash FROM tm_teacher_profiles -- "] as $inj) {
    $r = $ca->api('question-api.php', 'banks', ['q' => $inj], 'GET');
    t_ok($r['status'] === 200 && strpos($r['body'], 'secret bank') === false && strpos($r['body'], '$2y$') === false, 'search text ' . json_encode($inj) . ' is only text');
}
foreach (['id; DROP TABLE tm_wallets', 'title desc, (select 1)', '1 OR 1=1'] as $sort) {
    $r = $ca->api('question-api.php', 'banks', ['sort' => $sort, 'dir' => 'desc; drop'], 'GET');
    t_eq(200, $r['status'], 'a sort value ' . json_encode($sort) . ' falls back to the default order');
}
foreach (['1 OR 1=1', '1e1', '-1', '0x10', '1;'] as $id) {
    $r = $ca->api('question-api.php', 'questions', ['bank_id' => $id], 'GET');
    t_ok(in_array($r['status'], [404, 422], true), 'a bank id of ' . json_encode($id) . ' is refused (' . $r['status'] . ')');
}
$r = $ca->api('question-api.php', 'questions', ['bank_id' => [$bankB['id']]], 'GET');
t_ok(in_array($r['status'], [404, 422], true), 'an id sent as a list is refused');
t_ok((int) tm_val('SELECT COUNT(*) FROM tm_wallets') >= 3, 'the tables are all still there');

t_section('Sign-in protection and sessions');
$D = t_teacher('Teacher D', 'd@example.test');
$cd = new TmClient('teacher D');
for ($i = 0; $i < 5; $i++) {
    $cd->login('teacher', 'd@example.test', 'wrong-password-' . $i);
}
t_ok(!$cd->login('teacher', 'd@example.test', TM_TEST_PASSWORD), 'after 5 wrong passwords even the right one is refused for 15 minutes');
t_ok((int) tm_val("SELECT COUNT(*) FROM tm_admin_audit_logs WHERE action = 'login_failed'") >= 5, 'wrong passwords are logged');
$cx = new TmClient('session check');
$cx->get('index.php');
$before = preg_match('/tm_test_session\s+(\S+)/', (string) @file_get_contents($cx->cookies), $m) ? $m[1] : '';
$cx->login('teacher', 'a@example.test', TM_TEST_PASSWORD);
$after = preg_match('/tm_test_session\s+(\S+)/', (string) @file_get_contents($cx->cookies), $m) ? $m[1] : '';
t_ok($before !== '' && $after !== '' && $before !== $after, 'signing in gives a new session id (no session fixation)');
$hdr = (new TmClient('cookie check'))->get('index.php')['headers'];
t_ok((bool) preg_match('/Set-Cookie: tm_test_session=[^\r\n]*HttpOnly/i', $hdr) && (bool) preg_match('/Set-Cookie: tm_test_session=[^\r\n]*SameSite=(Lax|Strict)/i', $hdr), 'the session cookie is HttpOnly and SameSite');
$r = $cx->form('teacher-api.php', 'notifications_read', []);
$cx->request('POST', 'index.php', ['form' => ['do' => 'logout', '_csrf' => $cx->csrf]]);
t_eq(401, $cx->api('question-api.php', 'banks', [], 'GET')['status'], 'after signing out the old session no longer works');
$r = $cs->api('exam-api.php', 'student_exams', [], 'GET');
t_ok(strpos($r['body'], 'correct_answer') === false, 'the student\'s exam list carries no answers');

/* ---------------------------------------------------------------- 14 */
t_section('Test 14 — Sensitive admin actions are logged');
$S2 = t_student('Student T', 't@example.test');
$p = tm_payment_create($S2, $examA, 'mock');
t_mock_webhook(['id' => 'evt_sec_1', 'type' => 'payment.success', 'order_id' => $p['order_id'], 'payment_id' => 'mp_sec_1', 'amount' => 1000]);
$cadm->api('permission-api.php', 'lock', ['target_type' => 'bank', 'target_id' => $bankA['id'], 'reason' => 'Audit test']);
$cadm->api('permission-api.php', 'unlock', ['target_type' => 'bank', 'target_id' => $bankA['id']]);
$cadm->api('permission-api.php', 'grant', ['bank_id' => $bankA['id'], 'email' => 'b@example.test', 'can_view' => 1]);
$perm = tm_permission_active($bankA['id'], (int) $B['id']);
$cadm->api('permission-api.php', 'revoke', ['id' => (int) $perm['id'], 'reason' => 'Audit test']);
$cadm->api('admin-api.php', 'commission_save', ['scope' => 'global', 'teacher_percent' => '30', 'default_price' => '10', 'min_withdrawal' => '1', 'note' => 'Audit test']);
$cadm->api('wallet-api.php', 'adjust', ['teacher_id' => (int) $A['id'], 'direction' => 'credit', 'amount' => '1', 'reason' => 'Audit test bonus']);
$cadm->api('payment-api.php', 'refund', ['id' => (int) $p['payment_id'], 'reason' => 'Audit test refund']);
$cadm->api('teacher-api.php', 'set_status', ['id' => (int) $P['id'], 'status' => 'active']);
$cadm->request('GET', 'api/admin-api.php', ['query' => ['action' => 'export', 'kind' => 'payments']]);
$acc = tm_payout_account_save($A, ['method' => 'upi', 'upi_id' => 'teachera@okaxis']);
$wd = tm_withdraw_request($A, 100, $acc, 'audit-key-0001');
$wid = (int) $wd['withdrawal']['id'];
$cadm->api('withdrawal-api.php', 'approve', ['id' => $wid]);
$cadm->api('withdrawal-api.php', 'details', ['id' => $wid], 'GET');
$cadm->api('withdrawal-api.php', 'start_payout', ['id' => $wid, 'provider' => 'manual']);
$cadm->api('withdrawal-api.php', 'confirm_paid', ['id' => $wid, 'reference' => 'UTR246813579']);
$expected = ['lock', 'unlock', 'permission_granted', 'permission_revoked', 'commission_settings', 'wallet_adjustment', 'payment_refund', 'teacher_active',
             'report_exported', 'withdrawal_approved', 'payout_details_viewed', 'payout_started', 'payout_confirmed'];
foreach ($expected as $action) {
    $row = tm_one('SELECT * FROM tm_admin_audit_logs WHERE action = ? ORDER BY id DESC LIMIT 1', [$action]);
    t_ok($row && $row['actor_type'] === 'admin' && $row['actor_id'] === TM_TEST_ADMIN_EMAIL && (string) $row['ip'] !== '', "\"$action\" is logged with the admin and the IP address");
}
$row = tm_one("SELECT * FROM tm_admin_audit_logs WHERE action = 'wallet_adjustment' ORDER BY id DESC LIMIT 1");
t_ok(strpos((string) $row['details'], 'Audit test bonus') !== false, 'the log keeps the reason given');
t_eq(403, $ca->api('admin-api.php', 'audit_logs', [], 'GET')['status'], 'teachers cannot read the audit log');
$r = $cadm->api('admin-api.php', 'audit_logs', ['event' => 'lock'], 'GET');
t_ok(($r['json']['data']['total'] ?? 0) >= 1, 'the admin can search the audit log');
$r = $cadm->request('GET', 'api/admin-api.php', ['query' => ['action' => 'export', 'kind' => 'audit']]);
t_ok($r['status'] === 200 && stripos($r['headers'], 'text/csv') !== false && strpos($r['body'], 'payout_confirmed') !== false, 'the audit log downloads as CSV');
$v = tm_audit_verify();
t_ok($v['ok'] && $v['checked'] > 20, 'the hash chain checks out (' . $v['checked'] . ' entries)');
// Tampering: remove the database guard in this throwaway database and change one entry.
$pdo = t_pdo_admin(TmTest::$db);
$pdo->exec('DROP TRIGGER IF EXISTS tm_audit_no_update');
$victim = (int) tm_val("SELECT id FROM tm_admin_audit_logs WHERE action = 'wallet_adjustment' ORDER BY id DESC LIMIT 1");
$pdo->exec("UPDATE tm_admin_audit_logs SET details = '{\"amount\":1}' WHERE id = " . $victim);
$v = tm_audit_verify();
t_ok(!$v['ok'] && (int) $v['broken_at'] === $victim, 'a changed log entry is detected, at the right row (#' . $victim . ')');

t_section('Portal sign-in: "session" and "callback" adapters');
$portalHome = ['portal_login_url' => '/portal/login.php', 'portal_logout_url' => '/portal/logout.php'];
$sPort = t_start_module_server(['auth' => ['adapter' => 'session'] + $portalHome]);
$cPort = t_start_module_server(['auth' => ['adapter' => 'callback', 'callback_file' => __DIR__ . '/fake-portal-auth.php', 'callback' => 'test_portal_current_user'] + $portalHome]);

// --- session adapter: the module reads the portal's own PHP session ---
$pt = new TmClient('portal-teacher', $sPort);
t_eq(401, $pt->api('teacher-api.php', 'me', [], 'GET')['status'], 'session adapter: nobody signed in on the portal → 401');
$page = $pt->get('index.php');
t_ok(strpos($page['body'], 'href="/portal/login.php"') !== false && strpos($page['body'], 'name="password"') === false, 'the sign-in page sends people to the portal\'s sign-in, with no password form of its own');
$pt->get('tests/fake-portal.php', ['as' => 'teacher', 'id' => 'P-T-500', 'email' => 'portal.teacher@example.test', 'name' => 'Portal Teacher']);
$r = $pt->api('teacher-api.php', 'me', [], 'GET');
$row = tm_one('SELECT * FROM tm_teacher_profiles WHERE external_user_id = ?', ['P-T-500']);
t_ok($r['status'] === 200 && $row && $row['status'] === 'pending' && $row['password_hash'] === null, 'a portal teacher\'s first visit makes a pending profile linked to the portal id (no password stored)');
t_eq(403, $pt->api('question-api.php', 'banks', [], 'GET')['status'], 'a pending portal teacher cannot use the vault yet');
t_ok((int) tm_val("SELECT COUNT(*) FROM tm_notifications WHERE recipient_type = 'admin' AND title LIKE 'New teacher%'") > 0, 'the admin is told a new teacher is waiting');

$pa = new TmClient('portal-admin', $sPort);
$pa->get('tests/fake-portal.php', ['as' => 'admin', 'email' => 'portal.admin@example.test']);
$pa->refreshCsrf();
$r = $pa->api('teacher-api.php', 'set_status', ['id' => (int) $row['id'], 'status' => 'active', 'note' => 'checked']);
t_eq(200, $r['status'], 'a portal admin (admin flag in the portal session) approves the teacher');
$pt->refreshCsrf();
$r = $pt->api('question-api.php', 'bank_create', ['title' => 'Portal bank', 'subject' => 'Physics']);
t_eq(200, $r['status'], 'the approved portal teacher works in the vault, with the form token in the shared session');
$dash = $pt->get('teacher/index.php');
t_ok($dash['status'] === 200 && strpos($dash['body'], 'href="/portal/logout.php"') !== false && strpos($dash['body'], 'name="do" value="logout"') === false, 'dashboard: "Sign out" goes to the portal\'s sign-out page');
t_eq(404, $pt->api('question-api.php', 'question_get', ['id' => $bankB['question_ids'][0]], 'GET')['status'], 'the same privacy rules apply: another teacher\'s question is "not found"');
$ps = new TmClient('portal-student', $sPort);
$ps->get('tests/fake-portal.php', ['as' => 'student', 'id' => 'P-S-77', 'email' => 'portal.student@example.test', 'name' => 'Portal Student', 'verified' => '0']);
t_eq(403, $ps->api('payment-api.php', 'providers', [], 'GET')['status'], 'a portal student who has not finished registration cannot pay');
$ps->get('tests/fake-portal.php', ['as' => 'student', 'id' => 'P-S-77', 'email' => 'portal.student@example.test', 'name' => 'Portal Student', 'verified' => '1']);
t_eq(200, $ps->api('payment-api.php', 'providers', [], 'GET')['status'], 'after registration the same student can pay');
$pt->get('tests/fake-portal.php', ['as' => 'logout']);
t_eq(401, $pt->api('teacher-api.php', 'me', [], 'GET')['status'], 'signing out on the portal signs out of the module too');

// --- callback adapter: the module asks the site's own function ---
$ct = new TmClient('callback-teacher', $cPort);
t_eq(401, $ct->api('teacher-api.php', 'me', [], 'GET')['status'], 'callback adapter: the function says nobody → 401');
$ct->get('tests/fake-portal.php', ['as' => 'teacher', 'id' => 'P-T-500', 'email' => 'portal.teacher@example.test', 'name' => 'Portal Teacher']);
$r = $ct->api('teacher-api.php', 'me', [], 'GET');
t_eq((int) $row['id'], (int) ($r['json']['data']['id'] ?? 0), 'the same portal id maps to the same teacher profile');
t_eq(303, $ct->get('index.php')['status'], 'a signed-in portal user opening the module goes straight to the dashboard');
$ca = new TmClient('callback-admin', $cPort);
$ca->get('tests/fake-portal.php', ['as' => 'admin', 'id' => 'adm', 'email' => 'portal.admin@example.test', 'name' => 'Portal Admin']);
t_eq(200, $ca->api('admin-api.php', 'stats', [], 'GET')['status'], 'role "admin" from the function opens the admin API');
$cx = new TmClient('callback-odd', $cPort);
$cx->get('tests/fake-portal.php', ['as' => 'role', 'role' => 'superuser', 'id' => 'X1', 'email' => 'x@example.test', 'name' => 'X']);
t_eq(401, $cx->api('admin-api.php', 'stats', [], 'GET')['status'], 'an unknown role from the function is treated as nobody');
$cx->get('tests/fake-portal.php', ['as' => 'role', 'role' => 'teacher', 'id' => '', 'email' => 'y@example.test', 'name' => 'Y']);
t_eq(401, $cx->api('teacher-api.php', 'me', [], 'GET')['status'], 'a teacher without a portal id is treated as nobody');
t_eq(404, $ct->request('GET', 'tests/fake-portal-auth.php')['status'], 'the callback file itself shows nothing when opened');

t_finish();
