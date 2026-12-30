<?php
/*
 * The website's database as one MySQL / MariaDB file (.sql), for phpMyAdmin → Import:
 *   db_mysql_export(null, …)   every table, with a note on each table and column, and the version row
 *                              (database/student2_exam_portal_full.mysql.sql in the project)
 *   db_mysql_export($pdo, …)   the same, plus every row of the website's data now: a full backup
 *                              (website admin → Settings → Database → "Download the database")
 * Works whichever database the website uses (the database file, MySQL or PostgreSQL).
 * Used by admin.php. Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/site-db.php';

const DB_EXPORT_ROWS = 100;   // rows in one INSERT

/* What each table and column holds (shown as COMMENTs in phpMyAdmin). */
function db_export_notes() {
    return [
        'site_meta' => ['The database\'s own notes: its version (schema), when it was made, the next exam number.', [
            'name' => 'schema, created, next_exam_id, copied…', 'value' => 'Its value']],
        'site_students' => ['Student accounts (register.php). Students log in with their email and password.', [
            'email' => 'Log-in email, in small letters', 'learner_type' => 'student, teacher, parent…', 'board' => 'CBSE, ICSE, WBBSE…',
            'class_level' => 'Class, e.g. 10', 'guardian_email' => 'Parent / guardian email (optional)',
            'password_hash' => 'The password, scrambled with password_hash() (never the password itself)',
            'reset_hash' => '"Forgot password" link (SHA-256 of its token)', 'reset_until' => 'When that link stops working (Unix time)',
            'subject' => 'The subject the student studies now (their exams are chosen by it)', 'chapter' => 'The chapter the student studies now',
            'id_code' => 'The student\'s ID number, kept when they change their email (empty: made from the email)']],
        'site_exams' => ['Exams written in Admin → Exams.', [
            'id' => 'Exam number (exam.php?id=…)', 'chapter' => 'Chapter (used on certificates)', 'duration_minutes' => 'Time allowed',
            'pass_percent' => 'Percentage needed to pass', 'attempts_allowed' => '0 = any number', 'questions_per_attempt' => '0 = all questions',
            'shuffle_questions' => '1 = mixed order for each student', 'shuffle_options' => '1 = options in mixed order',
            'negative_marks' => 'Marks taken away for a wrong answer', 'show_answers' => '1 = students see the right answers after the exam',
            'published' => '1 = open for students', 'lock_screen' => '1 = the exam runs in full screen; leaving it is counted',
            'lock_limit' => 'The exam is sent by itself after leaving this many times (0 = only counted)',
            'board' => 'CBSE, TBSE… (empty: for every board)', 'fee_paise' => 'Fee for each attempt in paise (-1 = the site\'s exam fee, 0 = free)',
            'one_by_one' => '1 = one question at a time',
            'owner' => 'Exam Vault: the email of the teacher who made it (empty: the main admin); only they and the admins open it']],
        'site_questions' => ['The questions of each exam.', [
            'exam_id' => 'site_exams.id', 'id' => 'Question id inside the exam', 'sort_order' => 'Position in the exam',
            'question_type' => 'mcq, true_false or fill_blank', 'options' => 'The choices (JSON list)',
            'answer' => 'Right option number, or the right text (several separated by |)', 'page' => 'Page of the PDF it came from']],
        'site_attempts' => ['Every exam a student started or finished, with the questions they got and their answers.', [
            'id' => 'Attempt id (exam.php?result=…)', 'status' => 'running or done', 'started' => 'Unix time', 'deadline' => 'Unix time',
            'submitted' => 'Unix time', 'questions' => 'The questions as given to the student (JSON)', 'answers' => 'The student\'s answers (JSON)',
            'percentage' => 'Score in %', 'passed' => '1 = passed', 'note' => 'e.g. "time ran out"',
            'lock_screen' => '1 = taken in full screen', 'lock_limit' => 'Leaves allowed before it is sent by itself (0 = no limit)',
            'leaves' => 'Times the student left full screen, the tab or the window', 'lock_state' => 'When they left and came back (JSON)',
            'one_by_one' => '1 = one question at a time', 'position' => 'The question the student is on (0 = the first)',
            'try_number' => '1 = first attempt, 2 = first retest…', 'order_id' => 'The paid exam fee (site_orders.id) this attempt used',
            'q_times' => 'Seconds on each question, and when each was answered (JSON; Admin → Online Exam → Exam timing)']],
        'site_messages' => ['Messages sent with the contact page form.', [
            'seq' => 'Running number', 'answered_at' => 'When the admin marked it answered (empty: waiting)']],
        'site_registrations' => ['Every registration form sent (a copy, kept even if the account is removed).', [
            'seq' => 'Running number']],
        'site_certificates' => ['Certificates (Admin → Certificates). Anyone can check one at certificate.php with its code.', [
            'code' => 'Certificate number, e.g. SCO-7K3M-Q9XP', 'email' => 'Student\'s email (it shows in their account)',
            'title' => 'e.g. Certificate of Merit', 'line' => 'e.g. "for outstanding performance in"', 'course' => 'Exam, course or event',
            'score' => 'Grade or rank (older certificates)', 'issued_on' => 'Date (YYYY-MM-DD)', 'design' => 'classic, modern…',
            'attempt_id' => 'site_attempts.id when made from a result', 'exam_id' => 'site_exams.id', 'revoked_at' => 'When it was cancelled (empty: valid)',
            'message' => 'Short message for the student (written by the AI or the admin)', 'ai_name' => 'Gemini or Claude when the AI wrote the wording',
            'owner' => 'The teacher who made it by hand (empty: the main admin); other teachers do not see it']],
        'site_replies' => ['Replies to contact messages: the AI\'s drafts and the emails sent.', [
            'message_id' => 'site_messages.id', 'status' => 'draft, sent or failed', 'source' => 'ai or admin',
            'category' => 'exam, account, payment, complaint…', 'need' => 'What the person needs, in one line (by the AI)',
            'needs_human' => '1 = the AI said a person must answer']],
        'site_products' => ['Shop items: e-books, notes, question banks and video courses (Admin → Shop, Admin → Video courses).', [
            'kind' => 'ebook, notes, questionbank or video', 'cover' => 'Cover photo in contact-messages/shop/covers (\'\' = none)',
            'duration_minutes' => 'Running time of a video course, in minutes (30–180)', 'price_paise' => 'Price in paise (4900 = ₹49)', 'file_name' => 'Name the buyer\'s download gets',
            'file_path' => 'Stored file in contact-messages/shop/files (outside public_html)', 'file_size' => 'Bytes',
            'published' => '1 = on sale', 'sort_order' => 'Smaller first in the shop']],
        'site_orders' => ['Shop orders and exam fees. The download or exam opens only when the payment is approved (by the admin, by the AI when every check passed, from the wallet, or online when Razorpay or PhonePe confirms it).', [
            'id' => 'Order id (order.php?id=…; shown as SC-XXXXXXXX)', 'product_id' => 'site_products.id (exam:N = the fee of exam N)', 'amount_paise' => 'Amount in paise',
            'status' => 'awaiting_payment, submitted, approved, rejected or refunded', 'utr' => 'The 12-digit UPI reference number the buyer sent',
            'paid_from' => 'Buyer\'s UPI ID or bank name (optional)', 'screenshot' => 'Payment screenshot in contact-messages/shop/shots',
            'ai_verdict' => 'ok, suspicious, fake or unchecked (the AI\'s look at the screenshot)', 'ai_notes' => 'What the AI and the UTR rules found',
            'admin_note' => 'Note or reason sent to the buyer', 'downloads' => 'Times downloaded',
            'admin_mail' => 'The email asking the admins to check the UTR: sent, failed or none',
            'shot_hash' => 'SHA-256 of the screenshot (the same picture cannot pay for two orders)',
            'decided_by' => 'admin, ai (approved by the AI when every check passed), wallet or online (paid through the payment gateway)',
            'ai_checks' => 'The checks for approval by the AI, one per line (✓ passed, ✗ failed)',
            'pay_method' => 'How it was paid: empty = UPI with the UTR, wallet, or online (Razorpay or PhonePe: see gw_via)',
            'gw_link' => 'The Razorpay payment link, or the PhonePe merchant order id, made for this order', 'gw_url' => 'The page the buyer pays on',
            'gw_until' => 'When that payment page expires (Unix time)', 'gw_payment' => 'The Razorpay payment ID or PhonePe transaction ID that paid the order',
            'refunded_paise' => 'Money given back, in paise (to the wallet or the bank)', 'reminded' => '1 = the AI automation reminded the buyer to pay',
            'gw_via' => 'The payment gateway of gw_link: razorpay or phonepe (instamojo: older orders)']],
        'site_payment_claims' => ['UTRs and screenshots that paid for an order: each can pay for one order only.', [
            'claim' => 'utr:<12 digits>, shot:<SHA-256 of the screenshot>, gw:<Razorpay payment ID> or pp:<PhonePe transaction ID>', 'order_id' => 'site_orders.id']],
        'site_school_items' => ['The lists in Admin → School: classes, sections and subjects.', [
            'kind' => 'class, section or subject', 'name' => 'The name shown (for example 9, A or Science)', 'sort_order' => 'Order in the list']],
        'site_groups' => ['Student groups (Admin → School → Groups); an exam can be given to some groups only.', [
            'name' => 'The group\'s name', 'note' => 'A note for the teachers']],
        'site_group_members' => ['Who is in each group.', ['group_id' => 'site_groups.id', 'email' => 'site_students.email']],
        'site_staff' => ['System admins, teachers and office staff who sign in to the admin with their email, and the parts each may use.', [
            'role' => 'admin, teacher, class_teacher, office or manager', 'permissions' => 'The parts of the admin they may use, comma separated',
            'password_hash' => 'Their password, hashed (never stored as text)', 'active' => '1 = may sign in, 0 = turned off',
            'reset_hash' => 'SHA-256 of the emailed link to choose a password', 'reset_until' => 'When that link stops working (Unix time)',
            'vault_hash' => 'Exam Vault: their own password for opening exams, hashed (empty: not chosen yet)',
            'payout_upi' => 'Teacher earnings: the UPI ID their payouts go to', 'payout_name' => 'The name on their bank account',
            'payout_account' => 'Their bank account number', 'payout_ifsc' => 'Its IFSC code', 'payout_bank' => 'The bank and branch']],
        'site_parents' => ['Parents who sign in to the parent portal (parent.php); their children give this email as the parent\'s.', [
            'password_hash' => 'Their password, hashed (empty until they choose it with the emailed link)', 'active' => '1 = may sign in, 0 = turned off',
            'reset_hash' => 'SHA-256 of the emailed link to choose a password', 'reset_until' => 'When that link stops working (Unix time)']],
        'site_library' => ['The study library (library.php): PDFs of books, notes and question banks the teachers upload.', [
            'kind' => 'book, notes or qbank', 'file_path' => 'The PDF\'s name in the private shop folder', 'file_size' => 'Size in bytes',
            'uploaded_by' => 'The teacher or admin who uploaded it', 'downloads' => 'Times opened or downloaded', 'published' => '1 = students see it',
            'owner' => 'The email of the teacher who uploaded it (empty: the main admin); other teachers do not see it']],
        'site_notices' => ['The notice board (notices.php): notices, events, holidays and exam dates.', [
            'kind' => 'notice, event, holiday or exam', 'event_date' => 'The day of the event (YYYY-MM-DD), or empty',
            'audience' => 'all (everyone) or students (signed-in students only)', 'pinned' => '1 = shown first',
            'owner' => 'The email of the teacher who wrote it (empty: the main admin); only they and the admins change it']],
        'site_inbox' => ['Messages from the teachers to students (My account → Messages, and by email).', [
            'to_kind' => 'all, class, group or student', 'to_value' => 'The class ("9" or "9|A"), the group id or the student\'s email',
            'emailed' => 'How many students it was emailed to',
            'owner' => 'The email of the teacher who sent it (empty: the main admin); other teachers do not see it']],
        'site_exam_share' => ['Exam sharing (Exam Vault): each exam\'s share code and the admin\'s lock.', [
            'exam_id' => 'site_exams.id', 'locked' => '1 = locked by the admin: nobody but its owner and the admins can open it',
            'code_hash' => 'The share code, hashed (empty: none); a teacher who types it may read the exam', 'updated_by' => 'Who changed it last']],
        'site_exam_access' => ['Which teacher asked for, or may read, another person\'s exam (Exam Vault → Shared exams).', [
            'exam_id' => 'site_exams.id', 'email' => 'site_staff.email of the teacher', 'status' => 'pending (asked), open (may read it) or refused',
            'how' => 'asked, code (typed the share code) or given (opened by its owner or an admin)', 'note' => 'Why they asked',
            'decided_by' => 'Who said yes or no']],
        'site_earnings' => ['Teacher earnings: the teacher\'s share of each paid exam fee (and the share taken back when a fee is given back).', [
            'order_id' => 'site_orders.id of the exam fee', 'kind' => 'earn (the share) or back (taken back: the fee was given back)',
            'email' => 'The teacher who made the exam (empty: the main admin\'s exam, no share)', 'exam_id' => 'site_exams.id',
            'student' => 'The student\'s email', 'paid_paise' => 'The fee, in paise', 'percent' => 'The teacher\'s share then, in %',
            'share_paise' => 'The teacher\'s share, in paise (negative: taken back)', 'earned_at' => 'When the fee was approved']],
        'site_payouts' => ['Payouts the teachers ask for from their earnings (Admin → Teacher earnings).', [
            'id' => 'Payout id', 'email' => 'site_staff.email', 'amount_paise' => 'Amount in paise', 'method' => 'upi or bank',
            'status' => 'requested, approved (left the wallet), paid, rejected (back in the wallet) or cancelled',
            'reference' => 'The UTR or reference number of the money the admin sent', 'admin_note' => 'The admin\'s note for the teacher']],
        'site_inbox_read' => ['Which student has opened which message.', ['message_id' => 'site_inbox.id', 'email' => 'site_students.email']],
        'site_wallets' => ['The wallet (Admin → Wallet): what each student has in it.', [
            'email' => 'site_students.email', 'balance_paise' => 'Money in the wallet, in paise (10000 = ₹100)']],
        'site_wallet_tx' => ['Every change to a wallet: money added, spent, given back or changed by the admin.', [
            'id' => 'The time it was made (microseconds, in hex) and random letters, so the ids sort oldest to newest',
            'amount_paise' => 'Paise added (+) or taken (−)', 'balance_paise' => 'What the wallet had after it',
            'kind' => 'topup, purchase, refund, reversal, bonus or adjust', 'ref' => 'The order (site_orders.id), if any',
            'created_by' => 'student, admin, ai, online, or the email of the teacher who did it']],
        'site_slides' => ['The home page\'s sliders (Admin → Settings → Home page sliders).', [
            'kind' => 'hero (a big slide at the top) or feature (a card in the features slider)',
            'category' => 'exam, notice, notes, pdf, ebook, video or other', 'link' => 'Where its button goes',
            'icon' => 'An emoji for a feature card', 'image' => 'The picture\'s name in the private shop/slides folder',
            'published' => '1 = shown on the home page']],
        'site_refunds' => ['Money given back for an order (Shop → Refunds & returns), asked for by the student or done by the admin or by itself.', [
            'id' => 'The time it was made (microseconds, in hex) and random letters', 'order_id' => 'site_orders.id',
            'reason' => 'exam_cancelled, download, duplicate, admin or other', 'message' => 'What the student wrote, or why it was made',
            'status' => 'requested (waiting for the admin), waiting (the website looks again later), refunded, declined, fixed or manual (to pay back by hand)',
            'refund_to' => 'wallet or bank', 'gw_via' => 'razorpay or phonepe (instamojo: older ones), for a refund to the bank',
            'gw_refund' => 'The refund\'s id at Razorpay, or the id this website gave it at PhonePe', 'gw_state' => 'pending, done or failed (refunds to the bank)',
            'auto' => '1 = done by the website by itself', 'decided_by' => 'Who decided it', 'checked_at' => 'When the bank refund was last asked about']],
        'site_chats' => ['The "Ask us" chat on the website (chat.php; Admin → AI Assistant → Website chat).', [
            'id' => 'The chat\'s random key (kept in the visitor\'s browser tab)', 'page' => 'The page the chat started on',
            'turns' => 'The conversation as JSON: [{"who": "you" (the visitor) or "ai", "text": …, "at": …}, …]', 'asked' => 'How many messages the visitor sent',
            'name' => 'The name the visitor gave, if any', 'email' => 'The email address the visitor gave, if any', 'phone' => 'The phone number the visitor gave, if any',
            'message_id' => 'site_messages.id: the chat saved for the team once the visitor left a phone number or email', 'ai_name' => 'Gemini or Claude: the AI that answered last']],
        'site_auto_log' => ['What the AI automation did by itself (Admin → AI Automation → Activity).', [
            'job' => 'payments, close_exams, feedback, reminders, replies, digest, cleanup, assistant, paycheck (the automatic transaction check) or refunds', 'status' => 'ok, error or info',
            'title' => 'What happened, in one line', 'detail' => 'More about it', 'ai_name' => 'Gemini or Claude when an AI was asked']],
        'site_feedback' => ['The AI\'s feedback for a student on a finished exam (shown with the result).', [
            'attempt_id' => 'site_attempts.id', 'body' => 'The feedback', 'emailed' => '1 = emailed to the student']],
        'site_signins' => ['The admin\'s sign-in history: passwords, emailed codes, trusted browsers and security changes (Settings → Security).', [
            'who' => 'owner (the main admin) or staff:email', 'event' => 'signed_in, password_wrong, code_sent, code_wrong, backup_used, trusted, tfa_on, …',
            'ok' => '1 = it went through', 'ip' => 'The internet address', 'agent' => 'The browser']],
        'site_trusted' => ['Browsers an admin trusted for 30 days after typing the emailed code.', [
            'token_hash' => 'SHA-256 of the browser\'s secret (the secret itself is only in the browser\'s cookie)',
            'who' => 'owner or staff:email', 'pw_tag' => 'A tag of the password at the time: a new password ends the trust']],
    ];
}

/* A value written for MySQL: NULL, a number, or a quoted string (backslashes escaped, as MySQL expects). */
function db_mysql_value($v, $type) {
    if ($v === null) {
        return 'NULL';
    }
    if (preg_match('/^(INTEGER|BIGINT|SMALLINT)\b/', $type) && preg_match('/^-?\d+$/', (string) $v)) {
        return (string) $v;
    }
    return "'" . strtr((string) $v, ["\\" => "\\\\", "'" => "\\'", "\0" => "\\0", "\n" => "\\n", "\r" => "\\r", "\x1a" => "\\Z"]) . "'";
}

function db_mysql_comment($text) {
    return "'" . str_replace(["\\", "'"], ["\\\\", "''"], $text) . "'";
}

/* CREATE TABLE for MySQL, with the notes as COMMENTs. */
function db_mysql_create($table, $t) {
    $notes = db_export_notes()[$table] ?? ['', []];
    $types = ['{DATETIME}' => 'DATETIME', '{LONGTEXT}' => 'MEDIUMTEXT'];
    $lines = [];
    foreach ($t['columns'] as $name => $type) {
        $lines[] = '  `' . $name . '` ' . strtr($type, $types) . (isset($notes[1][$name]) ? ' COMMENT ' . db_mysql_comment($notes[1][$name]) : '');
    }
    $lines[] = '  PRIMARY KEY (' . implode(', ', array_map(function ($c) { return '`' . trim($c) . '`'; }, explode(',', $t['primary']))) . ')';
    foreach ($t['keys'] ?? [] as $key => $cols) {
        $lines[] = '  KEY `' . $key . '` (' . implode(', ', array_map(function ($c) { return '`' . trim($c) . '`'; }, explode(',', $cols))) . ')';
    }
    if (!empty($t['foreign'])) {
        $lines[] = '  ' . $t['foreign'];
    }
    return "CREATE TABLE IF NOT EXISTS `$table` (\n" . implode(",\n", $lines) . "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci" .
           ($notes[0] !== '' ? ' COMMENT=' . db_mysql_comment($notes[0]) : '') . ";\n";
}

/*
 * Writes the MySQL file through $emit (a function given each piece of text). With $pdo, every row
 * of every table is written too (read from that database). Returns the number of rows written.
 */
function db_mysql_export($pdo, $emit) {
    $tables = db_tables();
    $notes = db_export_notes();
    $withData = $pdo !== null;
    $counts = [];
    if ($withData) {
        foreach (array_keys($tables) as $table) {
            $counts[$table] = (int) db_value("SELECT COUNT(*) FROM $table", [], $pdo);
        }
    }
    $emit("-- =====================================================================================\n" .
          "-- Student Cart Online (studentcartonline.in) – the website's database \"" . DB_NAME . "\"\n" .
          "-- MySQL / MariaDB, schema version " . DB_SCHEMA_VERSION . ($withData ? ', with all the data of ' . date('Y-m-d H:i') . ' (server time)' : ', no data yet') . ".\n" .
          "-- =====================================================================================\n" .
          ($withData
            ? "-- A FULL BACKUP. It holds students' emails, phone numbers and scrambled passwords: keep it private.\n" .
              "-- To restore it: make an empty MySQL database (steps below), Import this file, then connect the website.\n" .
              "-- Rows that are already in the database are kept as they are (INSERT IGNORE).\n"
            : "-- Made by html_site/db-export.php from html_site/site-db.php; write it again after changing the tables.\n") .
          "--\n" .
          "-- HOW TO USE IT ON CPANEL\n" .
          "--  1. cPanel → MySQL® Databases → Create New Database: " . DB_NAME . "\n" .
          "--     (cPanel adds your account name in front, e.g. youruser_" . DB_NAME . ").\n" .
          "--  2. Same page → Add New User: a user name and a strong password (write them down).\n" .
          "--     Then \"Add User To Database\": choose that user and database → ALL PRIVILEGES → Make Changes.\n" .
          "--  3. cPanel → phpMyAdmin → click the database on the left → Import → choose this file → Import.\n" .
          "--  4. Website admin (https://studentcartonline.in/admin.html) → Settings → Database:\n" .
          "--       Database: MySQL / MariaDB   Server: localhost   Port: 3306 (or empty)\n" .
          "--       Database name: youruser_" . DB_NAME . "   User: youruser_…   Password: the user's password\n" .
          "--     → Connect. " . ($withData ? 'The website then uses the data in this file.'
                                         : 'The website copies its data (students, exams, results, orders…) into it.') . "\n" .
          "--  (Importing is optional: the website also makes these tables by itself when it connects.)\n" .
          "--\n" .
          "-- TABLES\n");
    foreach ($tables as $table => $t) {
        $emit(sprintf("--   %-20s %s%s\n", $table, $notes[$table][0] ?? '', $withData ? ' [' . $counts[$table] . ' rows]' : ''));
    }
    $emit("-- =====================================================================================\n\n" .
          "SET NAMES utf8mb4;\nSET time_zone = '+00:00';\nSET FOREIGN_KEY_CHECKS = 0;\n" .
          "SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';\n\n");
    $rows = 0;
    foreach ($tables as $table => $t) {
        $emit("-- -------------------------------------------------------------------------------------\n" .
              "-- $table: " . ($notes[$table][0] ?? '') . "\n" .
              "-- -------------------------------------------------------------------------------------\n" .
              db_mysql_create($table, $t) . "\n");
        $cols = array_keys($t['columns']);
        $head = "INSERT IGNORE INTO `$table` (`" . implode('`, `', $cols) . "`) VALUES\n";
        if (!$withData) {
            if ($table === 'site_meta') {
                $emit("INSERT IGNORE INTO `site_meta` (`name`, `value`) VALUES\n('schema', '" . DB_SCHEMA_VERSION . "');\n\n");
            }
            continue;
        }
        $st = $pdo->query("SELECT * FROM $table ORDER BY " . $t['primary']);
        $batch = [];
        while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
            $vals = [];
            foreach ($t['columns'] as $name => $type) {
                $vals[] = db_mysql_value(array_key_exists($name, $r) ? $r[$name] : null, $type);
            }
            $batch[] = '(' . implode(', ', $vals) . ')';
            $rows++;
            if (count($batch) >= DB_EXPORT_ROWS) {
                $emit($head . implode(",\n", $batch) . ";\n");
                $batch = [];
            }
        }
        if ($batch) {
            $emit($head . implode(",\n", $batch) . ";\n");
        }
        $emit("\n");
    }
    $emit("SET FOREIGN_KEY_CHECKS = 1;\n-- End of file (" . ($withData ? "$rows rows" : 'tables only') . ").\n");
    return $rows;
}

/* The file as text (for the project's database folder). */
function db_mysql_export_text($pdo = null) {
    $out = '';
    db_mysql_export($pdo, function ($s) use (&$out) { $out .= $s; });
    return $out;
}

/* Website admin → Settings → Database → "Download the database": all the data, as a MySQL file. */
function db_mysql_download() {
    $pdo = db();
    @set_time_limit(0);
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();                      // other admin pages keep working during a big download
    }
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/sql; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . DB_NAME . '-' . date('Y-m-d-His') . '.sql"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    db_mysql_export($pdo, function ($s) { echo $s; });
    exit;
}
