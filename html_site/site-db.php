<?php
/*
 * The website's SQL database, "student2_exam_portal": student accounts, exams and their questions,
 * exam attempts and results, contact messages and registrations, certificates, and the replies to
 * contact messages (written by the admin or by the AI).
 *
 * Which database:
 *   - MySQL / MariaDB (cPanel → MySQL Databases), or PostgreSQL, when contact-settings.php names one:
 *       'db_name' => 'cpaneluser_student2_exam_portal', 'db_user' => '…', 'db_password' => '…',
 *       optional: 'db_host' => 'localhost', 'db_port' => '', 'db_driver' => 'mysql' (or 'pgsql').
 *     The website admin → Settings → Database fills these in for you.
 *   - Otherwise a database file (SQLite) with the same tables:
 *       contact-messages/student2_exam_portal.sqlite, in the private folder next to public_html.
 *
 * The first time a database is used its tables are made (the same as database/*.sql in the
 * project), and what the website kept in files before (students.json, exams.json, attempts/,
 * messages.csv, registrations.csv) is copied into it. Those files are left as they were.
 *
 * Used by contact-storage.php (and so by every PHP page). Not a page of its own.
 */

if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === basename(__FILE__)) {
    http_response_code(404);
    exit;
}

require_once __DIR__ . '/contact-storage.php';

const DB_NAME = 'student2_exam_portal';
const DB_SCHEMA_VERSION = '21';   // 2: site_certificates and site_replies; 3: chapters, and certificate details from the AI; 4: the shop; 5: admin emails of orders; 6: payments approved by the AI; 7: full-screen exams; 8: classes, groups, teachers, notices, messages to students, question levels; 9: parent accounts, password links for teachers, the study library; 10: board, fee and one question at a time for exams, the subject and chapter a student studies, paid attempts and retests; 11: the wallet, online payment, the AI automation log and the AI's feedback on exams; 12: the admin's sign-in history and trusted browsers (two-step sign-in); 13: PhonePe beside Instamojo (which gateway an order was paid with), and refunds (site_refunds); 14: video courses (an item's cover photo and running time); 15: the home page's sliders (site_slides); 16: answer marks (a ✓ by an option, "Ans: (b)" after a question) taken out of the questions students see; 17: the website's chat (site_chats); 18: a student's ID number kept when they change their email (site_students.id_code); 19: the Exam Vault: who made each exam (site_exams.owner) and each teacher's vault password (site_staff.vault_hash); 20: exams shared between teachers (site_exam_share, site_exam_access), teachers' earnings and payouts (site_earnings, site_payouts, site_staff.payout_*), and who wrote each library PDF, notice, message and hand-made certificate (owner); 21: how long each question of an exam took (site_attempts.q_times, timing-store.php)
const DB_DRIVERS = ['mysql' => 'MySQL / MariaDB', 'pgsql' => 'PostgreSQL', 'sqlite' => 'Database file (SQLite)'];

/* Where the database cannot be used: the pages show a short "try again later" instead of an error. */
class DbUnavailable extends RuntimeException {}

/*
 * The tables. Types are written once for all three databases: {DATETIME} and {LONGTEXT} become
 * the right type for each. Every table name starts with site_ so the tables can share a database
 * with other programs (for example the old Django exam portal).
 */
function db_tables() {
    return [
        'site_meta' => [
            'columns' => [
                'name' => 'VARCHAR(50) NOT NULL',
                'value' => 'VARCHAR(255) NOT NULL',
            ],
            'primary' => 'name',
        ],
        'site_students' => [
            'columns' => [
                'email' => 'VARCHAR(191) NOT NULL',
                'first_name' => 'VARCHAR(150) NOT NULL',
                'last_name' => 'VARCHAR(150) NOT NULL',
                'phone' => 'VARCHAR(40) NOT NULL',
                'learner_type' => 'VARCHAR(20) NOT NULL',
                'board' => 'VARCHAR(60) NOT NULL',
                'class_level' => 'VARCHAR(20) NOT NULL',
                'institution' => 'VARCHAR(200) NOT NULL',
                'guardian_email' => 'VARCHAR(254) NOT NULL',
                'password_hash' => 'VARCHAR(255) NOT NULL',
                'reset_hash' => 'CHAR(64) NULL',
                'reset_until' => 'BIGINT NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'section' => "VARCHAR(40) NOT NULL DEFAULT ''",
                'subject' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'chapter' => "VARCHAR(150) NOT NULL DEFAULT ''",
                'id_code' => "VARCHAR(20) NOT NULL DEFAULT ''",
            ],
            'primary' => 'email',
        ],
        'site_exams' => [
            'columns' => [
                'id' => 'INTEGER NOT NULL',
                'title' => 'VARCHAR(200) NOT NULL',
                'subject' => 'VARCHAR(100) NOT NULL',
                'class_level' => 'VARCHAR(40) NOT NULL',
                'chapter' => "VARCHAR(150) NOT NULL DEFAULT ''",
                'description' => 'TEXT NOT NULL',
                'duration_minutes' => 'INTEGER NOT NULL',
                'pass_percent' => 'INTEGER NOT NULL',
                'attempts_allowed' => 'INTEGER NOT NULL',
                'questions_per_attempt' => 'INTEGER NOT NULL',
                'shuffle_questions' => 'SMALLINT NOT NULL',
                'shuffle_options' => 'SMALLINT NOT NULL',
                'negative_marks' => 'DECIMAL(6,2) NOT NULL',
                'show_answers' => 'SMALLINT NOT NULL',
                'published' => 'SMALLINT NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'lock_screen' => 'SMALLINT NOT NULL DEFAULT 1',
                'lock_limit' => 'INTEGER NOT NULL DEFAULT 3',
                'group_ids' => "VARCHAR(500) NOT NULL DEFAULT ''",
                'board' => "VARCHAR(60) NOT NULL DEFAULT ''",
                'fee_paise' => 'INTEGER NOT NULL DEFAULT -1',
                'one_by_one' => 'SMALLINT NOT NULL DEFAULT 1',
                'owner' => "VARCHAR(191) NOT NULL DEFAULT ''",   // Exam Vault: the teacher's email who made it ('' = the main admin)
            ],
            'primary' => 'id',
        ],
        'site_questions' => [
            'columns' => [
                'exam_id' => 'INTEGER NOT NULL',
                'id' => 'VARCHAR(20) NOT NULL',
                'sort_order' => 'INTEGER NOT NULL',
                'question_type' => 'VARCHAR(20) NOT NULL',
                'question' => 'TEXT NOT NULL',
                'options' => 'TEXT NOT NULL',
                'answer' => 'VARCHAR(300) NOT NULL',
                'explanation' => 'TEXT NOT NULL',
                'marks' => 'INTEGER NOT NULL',
                'page' => 'VARCHAR(40) NOT NULL',
                'level' => "VARCHAR(10) NOT NULL DEFAULT ''",
                'topic' => "VARCHAR(100) NOT NULL DEFAULT ''",
            ],
            'primary' => 'exam_id, id',
            'foreign' => 'FOREIGN KEY (exam_id) REFERENCES site_exams (id) ON DELETE CASCADE',
            'keys' => ['site_questions_order' => 'exam_id, sort_order'],
        ],
        'site_attempts' => [
            'columns' => [
                'id' => 'CHAR(20) NOT NULL',
                'exam_id' => 'INTEGER NOT NULL',
                'exam_title' => 'VARCHAR(200) NOT NULL',
                'email' => 'VARCHAR(191) NOT NULL',
                'name' => 'VARCHAR(301) NOT NULL',
                'status' => 'VARCHAR(10) NOT NULL',
                'started' => 'BIGINT NOT NULL',
                'deadline' => 'BIGINT NOT NULL',
                'submitted' => 'BIGINT NULL',
                'negative_marks' => 'DECIMAL(6,2) NOT NULL',
                'pass_percent' => 'INTEGER NOT NULL',
                'show_answers' => 'SMALLINT NOT NULL',
                'questions' => '{LONGTEXT} NOT NULL',
                'answers' => '{LONGTEXT} NOT NULL',
                'score' => 'DECIMAL(10,2) NULL',
                'total_marks' => 'INTEGER NULL',
                'correct' => 'INTEGER NULL',
                'wrong' => 'INTEGER NULL',
                'unanswered' => 'INTEGER NULL',
                'percentage' => 'DECIMAL(5,1) NULL',
                'passed' => 'SMALLINT NULL',
                'note' => 'VARCHAR(255) NULL',
                'lock_screen' => 'SMALLINT NOT NULL DEFAULT 0',
                'lock_limit' => 'INTEGER NOT NULL DEFAULT 0',
                'leaves' => 'INTEGER NOT NULL DEFAULT 0',
                'lock_state' => "VARCHAR(2000) NOT NULL DEFAULT ''",
                'one_by_one' => 'SMALLINT NOT NULL DEFAULT 0',
                'position' => 'INTEGER NOT NULL DEFAULT 0',
                'try_number' => 'INTEGER NOT NULL DEFAULT 1',
                'order_id' => "VARCHAR(24) NOT NULL DEFAULT ''",
                'q_times' => 'TEXT NULL',                 // 21: the time of each question (JSON, timing-store.php)
            ],
            'primary' => 'id',
            'keys' => ['site_attempts_student' => 'email, exam_id', 'site_attempts_done' => 'status, submitted'],
        ],
        'site_messages' => [
            'columns' => [
                'id' => 'VARCHAR(24) NOT NULL',
                'seq' => 'BIGINT NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'name' => 'VARCHAR(100) NOT NULL',
                'email' => 'VARCHAR(254) NOT NULL',
                'phone' => 'VARCHAR(40) NOT NULL',
                'topic' => 'VARCHAR(100) NOT NULL',
                'message' => 'TEXT NOT NULL',
                'answered_at' => '{DATETIME} NULL',
            ],
            'primary' => 'id',
            'keys' => ['site_messages_seq' => 'seq'],
        ],
        'site_registrations' => [
            'columns' => [
                'id' => 'VARCHAR(24) NOT NULL',
                'seq' => 'BIGINT NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'first_name' => 'VARCHAR(150) NOT NULL',
                'last_name' => 'VARCHAR(150) NOT NULL',
                'email' => 'VARCHAR(191) NOT NULL',
                'phone' => 'VARCHAR(40) NOT NULL',
                'learner_type' => 'VARCHAR(20) NOT NULL',
                'board' => 'VARCHAR(60) NOT NULL',
                'class_level' => 'VARCHAR(20) NOT NULL',
                'institution' => 'VARCHAR(200) NOT NULL',
                'guardian_email' => 'VARCHAR(254) NOT NULL',
            ],
            'primary' => 'id',
            'keys' => ['site_registrations_email' => 'email', 'site_registrations_seq' => 'seq'],
        ],
        'site_certificates' => [
            'columns' => [
                'code' => 'VARCHAR(20) NOT NULL',
                'email' => 'VARCHAR(191) NOT NULL',
                'name' => 'VARCHAR(200) NOT NULL',
                'title' => 'VARCHAR(120) NOT NULL',
                'line' => 'VARCHAR(400) NOT NULL',
                'course' => 'VARCHAR(200) NOT NULL',
                'score' => 'VARCHAR(80) NOT NULL',
                'issued_on' => 'VARCHAR(10) NOT NULL',
                'design' => 'VARCHAR(20) NOT NULL',
                'signer' => 'VARCHAR(100) NOT NULL',
                'signer_role' => 'VARCHAR(100) NOT NULL',
                'attempt_id' => 'VARCHAR(20) NULL',
                'exam_id' => 'INTEGER NULL',
                'revoked_at' => '{DATETIME} NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'class_level' => "VARCHAR(40) NOT NULL DEFAULT ''",
                'subject' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'chapter' => "VARCHAR(150) NOT NULL DEFAULT ''",
                'marks' => "VARCHAR(40) NOT NULL DEFAULT ''",
                'percent' => "VARCHAR(12) NOT NULL DEFAULT ''",
                'message' => "VARCHAR(600) NOT NULL DEFAULT ''",
                'ai_name' => "VARCHAR(20) NOT NULL DEFAULT ''",
                'owner' => "VARCHAR(191) NOT NULL DEFAULT ''",   // a hand-made one: the teacher's email who made it ('' = the main admin)
            ],
            'primary' => 'code',
            'keys' => ['site_certificates_email' => 'email', 'site_certificates_attempt' => 'attempt_id'],
        ],
        'site_replies' => [
            'columns' => [
                'id' => 'VARCHAR(24) NOT NULL',
                'message_id' => 'VARCHAR(24) NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'status' => 'VARCHAR(10) NOT NULL',
                'source' => 'VARCHAR(10) NOT NULL',
                'ai_name' => 'VARCHAR(20) NOT NULL',
                'category' => 'VARCHAR(30) NOT NULL',
                'need' => 'VARCHAR(300) NOT NULL',
                'needs_human' => 'SMALLINT NOT NULL',
                'subject' => 'VARCHAR(200) NOT NULL',
                'body' => 'TEXT NOT NULL',
                'error' => 'VARCHAR(300) NOT NULL',
                'sent_at' => '{DATETIME} NULL',
            ],
            'primary' => 'id',
            'keys' => ['site_replies_message' => 'message_id'],
        ],
        'site_products' => [
            'columns' => [
                'id' => 'VARCHAR(20) NOT NULL',
                'kind' => 'VARCHAR(20) NOT NULL',
                'title' => 'VARCHAR(200) NOT NULL',
                'description' => 'TEXT NOT NULL',
                'class_level' => "VARCHAR(40) NOT NULL DEFAULT ''",
                'subject' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'price_paise' => 'INTEGER NOT NULL',
                'file_name' => 'VARCHAR(200) NOT NULL',
                'file_path' => 'VARCHAR(255) NOT NULL',
                'file_size' => 'BIGINT NOT NULL',
                'pages' => "VARCHAR(20) NOT NULL DEFAULT ''",
                'published' => 'SMALLINT NOT NULL',
                'cover' => "VARCHAR(64) NOT NULL DEFAULT ''",
                'duration_minutes' => 'INTEGER NOT NULL DEFAULT 0',
                'sort_order' => 'INTEGER NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'updated_at' => '{DATETIME} NOT NULL',
            ],
            'primary' => 'id',
        ],
        'site_orders' => [
            'columns' => [
                'id' => 'VARCHAR(24) NOT NULL',
                'product_id' => 'VARCHAR(20) NOT NULL',
                'product_title' => 'VARCHAR(200) NOT NULL',
                'email' => 'VARCHAR(191) NOT NULL',
                'name' => 'VARCHAR(200) NOT NULL',
                'amount_paise' => 'INTEGER NOT NULL',
                'status' => 'VARCHAR(20) NOT NULL',
                'utr' => 'VARCHAR(40) NOT NULL',
                'paid_from' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'screenshot' => 'VARCHAR(80) NOT NULL',
                'submitted_at' => '{DATETIME} NULL',
                'ai_verdict' => 'VARCHAR(20) NOT NULL',
                'ai_notes' => 'VARCHAR(1000) NOT NULL',
                'ai_name' => 'VARCHAR(20) NOT NULL',
                'admin_note' => 'VARCHAR(500) NOT NULL',
                'decided_at' => '{DATETIME} NULL',
                'downloads' => 'INTEGER NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'admin_mail' => "VARCHAR(10) NOT NULL DEFAULT ''",
                'shot_hash' => "VARCHAR(64) NOT NULL DEFAULT ''",
                'decided_by' => "VARCHAR(10) NOT NULL DEFAULT ''",
                'ai_checks' => "VARCHAR(2000) NOT NULL DEFAULT ''",
                'pay_method' => "VARCHAR(10) NOT NULL DEFAULT ''",
                'gw_link' => "VARCHAR(40) NOT NULL DEFAULT ''",
                'gw_url' => "VARCHAR(255) NOT NULL DEFAULT ''",
                'gw_until' => 'BIGINT NOT NULL DEFAULT 0',
                'gw_payment' => "VARCHAR(40) NOT NULL DEFAULT ''",
                'refunded_paise' => 'INTEGER NOT NULL DEFAULT 0',
                'reminded' => 'SMALLINT NOT NULL DEFAULT 0',
                'gw_via' => "VARCHAR(12) NOT NULL DEFAULT ''",
            ],
            'primary' => 'id',
            'keys' => ['site_orders_email' => 'email', 'site_orders_utr' => 'utr', 'site_orders_status' => 'status'],
        ],
        // The wallet (an add-on): each student's balance, and every change to it (site_wallet_tx).
        'site_wallets' => [
            'columns' => [
                'email' => 'VARCHAR(191) NOT NULL',
                'balance_paise' => 'BIGINT NOT NULL',
                'updated_at' => '{DATETIME} NOT NULL',
            ],
            'primary' => 'email',
        ],
        'site_wallet_tx' => [
            'columns' => [
                'id' => 'VARCHAR(40) NOT NULL',
                'email' => 'VARCHAR(191) NOT NULL',
                'amount_paise' => 'BIGINT NOT NULL',
                'balance_paise' => 'BIGINT NOT NULL',
                'kind' => 'VARCHAR(12) NOT NULL',
                'ref' => 'VARCHAR(40) NOT NULL',
                'note' => 'VARCHAR(300) NOT NULL',
                'created_by' => 'VARCHAR(191) NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
            ],
            'primary' => 'id',
            'keys' => ['site_wallet_tx_email' => 'email, created_at'],
        ],
        // Money given back for an order (Shop → Refunds & returns): asked by the student, done by the admin, or done by itself.
        'site_refunds' => [
            'columns' => [
                'id' => 'CHAR(20) NOT NULL',
                'order_id' => 'VARCHAR(24) NOT NULL',
                'email' => 'VARCHAR(191) NOT NULL',
                'amount_paise' => 'INTEGER NOT NULL',
                'reason' => 'VARCHAR(20) NOT NULL',
                'message' => 'VARCHAR(1000) NOT NULL',
                'status' => 'VARCHAR(12) NOT NULL',
                'refund_to' => "VARCHAR(10) NOT NULL DEFAULT ''",
                'gw_via' => "VARCHAR(12) NOT NULL DEFAULT ''",
                'gw_refund' => "VARCHAR(64) NOT NULL DEFAULT ''",
                'gw_state' => "VARCHAR(12) NOT NULL DEFAULT ''",
                'note' => "VARCHAR(500) NOT NULL DEFAULT ''",
                'auto' => 'SMALLINT NOT NULL DEFAULT 0',
                'created_at' => '{DATETIME} NOT NULL',
                'decided_at' => '{DATETIME} NULL',
                'decided_by' => "VARCHAR(191) NOT NULL DEFAULT ''",
                'checked_at' => '{DATETIME} NULL',
            ],
            'primary' => 'id',
            'keys' => ['site_refunds_order' => 'order_id', 'site_refunds_status' => 'status'],
        ],
        // The home page's sliders (Admin → Settings → Home page sliders): hero slides and feature cards.
        'site_slides' => [
            'columns' => [
                'id' => 'CHAR(20) NOT NULL',
                'kind' => 'VARCHAR(10) NOT NULL',
                'category' => 'VARCHAR(12) NOT NULL',
                'title' => 'VARCHAR(200) NOT NULL',
                'body' => 'VARCHAR(1000) NOT NULL',
                'link' => 'VARCHAR(300) NOT NULL',
                'button' => 'VARCHAR(60) NOT NULL',
                'icon' => 'VARCHAR(16) NOT NULL',
                'image' => 'VARCHAR(64) NOT NULL',
                'sort_order' => 'INTEGER NOT NULL',
                'published' => 'SMALLINT NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
            ],
            'primary' => 'id',
            'keys' => ['site_slides_kind' => 'kind'],
        ],
        // The "Ask us" chat on the website (chat.php): each conversation, and the contact details a visitor gave.
        'site_chats' => [
            'columns' => [
                'id' => 'CHAR(24) NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'updated_at' => '{DATETIME} NOT NULL',
                'page' => 'VARCHAR(200) NOT NULL',
                'turns' => '{LONGTEXT} NOT NULL',
                'asked' => 'INTEGER NOT NULL',
                'name' => 'VARCHAR(100) NOT NULL',
                'email' => 'VARCHAR(254) NOT NULL',
                'phone' => 'VARCHAR(40) NOT NULL',
                'message_id' => "VARCHAR(24) NOT NULL DEFAULT ''",
                'ai_name' => "VARCHAR(20) NOT NULL DEFAULT ''",
            ],
            'primary' => 'id',
            'keys' => ['site_chats_time' => 'updated_at'],
        ],
        // What the AI automation did by itself (Admin → AI Automation → Activity).
        'site_auto_log' => [
            'columns' => [
                'id' => 'CHAR(20) NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'job' => 'VARCHAR(20) NOT NULL',
                'status' => 'VARCHAR(10) NOT NULL',
                'title' => 'VARCHAR(255) NOT NULL',
                'detail' => 'TEXT NOT NULL',
                'ai_name' => "VARCHAR(20) NOT NULL DEFAULT ''",
            ],
            'primary' => 'id',
            'keys' => ['site_auto_log_time' => 'created_at'],
        ],
        // The AI's feedback for a student on a finished exam (shown with the result).
        'site_feedback' => [
            'columns' => [
                'attempt_id' => 'CHAR(20) NOT NULL',
                'email' => 'VARCHAR(191) NOT NULL',
                'body' => 'TEXT NOT NULL',
                'ai_name' => 'VARCHAR(20) NOT NULL',
                'emailed' => 'SMALLINT NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
            ],
            'primary' => 'attempt_id',
            'keys' => ['site_feedback_email' => 'email'],
        ],
        // The admin's sign-ins: passwords, emailed codes, trusted browsers and security changes (Settings → Security).
        'site_signins' => [
            'columns' => [
                'id' => 'CHAR(20) NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'who' => 'VARCHAR(191) NOT NULL',
                'event' => 'VARCHAR(20) NOT NULL',
                'ok' => 'SMALLINT NOT NULL',
                'ip' => "VARCHAR(45) NOT NULL DEFAULT ''",
                'agent' => "VARCHAR(255) NOT NULL DEFAULT ''",
                'detail' => "VARCHAR(255) NOT NULL DEFAULT ''",
            ],
            'primary' => 'id',
            'keys' => ['site_signins_who' => 'who, created_at'],
        ],
        // Browsers an admin trusted for 30 days (only a hash of the browser's secret is kept).
        'site_trusted' => [
            'columns' => [
                'id' => 'CHAR(20) NOT NULL',
                'token_hash' => 'CHAR(64) NOT NULL',
                'who' => 'VARCHAR(191) NOT NULL',
                'pw_tag' => 'VARCHAR(64) NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'expires_at' => '{DATETIME} NOT NULL',
                'last_used' => '{DATETIME} NOT NULL',
                'ip' => "VARCHAR(45) NOT NULL DEFAULT ''",
                'agent' => "VARCHAR(255) NOT NULL DEFAULT ''",
            ],
            'primary' => 'id',
            'keys' => ['site_trusted_who' => 'who'],
        ],
        // A UTR or a screenshot that paid for an order: the primary key lets only one order have it.
        'site_payment_claims' => [
            'columns' => [
                'claim' => 'VARCHAR(100) NOT NULL',
                'order_id' => 'VARCHAR(24) NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
            ],
            'primary' => 'claim',
        ],
        // Classes, sections and subjects the school uses (the lists in the forms).
        'site_school_items' => [
            'columns' => [
                'kind' => 'VARCHAR(10) NOT NULL',
                'name' => 'VARCHAR(100) NOT NULL',
                'sort_order' => 'INTEGER NOT NULL',
            ],
            'primary' => 'kind, name',
        ],
        // Groups of students (a batch, a coaching group …): exams and messages can be for a group.
        'site_groups' => [
            'columns' => [
                'id' => 'INTEGER NOT NULL',
                'name' => 'VARCHAR(100) NOT NULL',
                'note' => 'VARCHAR(255) NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
            ],
            'primary' => 'id',
        ],
        'site_group_members' => [
            'columns' => [
                'group_id' => 'INTEGER NOT NULL',
                'email' => 'VARCHAR(191) NOT NULL',
            ],
            'primary' => 'group_id, email',
            'keys' => ['site_group_members_email' => 'email'],
        ],
        // Teachers and other staff: they sign in to the admin with their email and see only what they may use.
        'site_staff' => [
            'columns' => [
                'email' => 'VARCHAR(191) NOT NULL',
                'name' => 'VARCHAR(150) NOT NULL',
                'phone' => 'VARCHAR(40) NOT NULL',
                'subject' => 'VARCHAR(100) NOT NULL',
                'role' => 'VARCHAR(20) NOT NULL',
                'permissions' => 'VARCHAR(500) NOT NULL',
                'password_hash' => 'VARCHAR(255) NOT NULL',
                'active' => 'SMALLINT NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'last_login' => '{DATETIME} NULL',
                'reset_hash' => 'CHAR(64) NULL',
                'reset_until' => 'BIGINT NULL',
                'vault_hash' => "VARCHAR(255) NOT NULL DEFAULT ''",   // Exam Vault: their own password for opening exams
                // Teacher earnings: where their payouts go (a UPI ID, or a bank account)
                'payout_upi' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'payout_name' => "VARCHAR(150) NOT NULL DEFAULT ''",
                'payout_account' => "VARCHAR(40) NOT NULL DEFAULT ''",
                'payout_ifsc' => "VARCHAR(20) NOT NULL DEFAULT ''",
                'payout_bank' => "VARCHAR(100) NOT NULL DEFAULT ''",
            ],
            'primary' => 'email',
        ],
        // Parents' sign-ins (the parent portal): the email a student gave as the guardian's.
        'site_parents' => [
            'columns' => [
                'email' => 'VARCHAR(191) NOT NULL',
                'name' => 'VARCHAR(150) NOT NULL',
                'phone' => 'VARCHAR(40) NOT NULL',
                'password_hash' => 'VARCHAR(255) NOT NULL',
                'active' => 'SMALLINT NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'last_login' => '{DATETIME} NULL',
                'reset_hash' => 'CHAR(64) NULL',
                'reset_until' => 'BIGINT NULL',
            ],
            'primary' => 'email',
        ],
        // The study library: books, notes and question banks (PDF) the teachers upload for the students.
        'site_library' => [
            'columns' => [
                'id' => 'CHAR(20) NOT NULL',
                'kind' => 'VARCHAR(10) NOT NULL',
                'title' => 'VARCHAR(200) NOT NULL',
                'subject' => 'VARCHAR(100) NOT NULL',
                'class_level' => 'VARCHAR(20) NOT NULL',
                'description' => 'TEXT NOT NULL',
                'file_name' => 'VARCHAR(200) NOT NULL',
                'file_path' => 'VARCHAR(100) NOT NULL',
                'file_size' => 'BIGINT NOT NULL',
                'uploaded_by' => 'VARCHAR(191) NOT NULL',
                'downloads' => 'INTEGER NOT NULL',
                'published' => 'SMALLINT NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'owner' => "VARCHAR(191) NOT NULL DEFAULT ''",   // the teacher's email who uploaded it ('' = the main admin)
            ],
            'primary' => 'id',
        ],
        // The notice board: notices and events (for everyone, or for students only).
        'site_notices' => [
            'columns' => [
                'id' => 'CHAR(20) NOT NULL',
                'kind' => 'VARCHAR(10) NOT NULL',
                'title' => 'VARCHAR(200) NOT NULL',
                'body' => 'TEXT NOT NULL',
                'event_date' => 'VARCHAR(10) NOT NULL',
                'event_time' => 'VARCHAR(10) NOT NULL',
                'place' => 'VARCHAR(200) NOT NULL',
                'audience' => 'VARCHAR(10) NOT NULL',
                'pinned' => 'SMALLINT NOT NULL',
                'author' => 'VARCHAR(150) NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'owner' => "VARCHAR(191) NOT NULL DEFAULT ''",   // the teacher's email who wrote it ('' = the main admin)
            ],
            'primary' => 'id',
        ],
        // Messages from the school to students (all, a class, a section, a group or one student).
        'site_inbox' => [
            'columns' => [
                'id' => 'CHAR(20) NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
                'sender' => 'VARCHAR(150) NOT NULL',
                'to_kind' => 'VARCHAR(10) NOT NULL',
                'to_value' => 'VARCHAR(191) NOT NULL',
                'subject' => 'VARCHAR(200) NOT NULL',
                'body' => 'TEXT NOT NULL',
                'emailed' => 'INTEGER NOT NULL',
                'owner' => "VARCHAR(191) NOT NULL DEFAULT ''",   // the teacher's email who sent it ('' = the main admin)
            ],
            'primary' => 'id',
        ],
        'site_inbox_read' => [
            'columns' => [
                'message_id' => 'CHAR(20) NOT NULL',
                'email' => 'VARCHAR(191) NOT NULL',
                'read_at' => '{DATETIME} NOT NULL',
            ],
            'primary' => 'message_id, email',
        ],
        // Exam sharing (Exam Vault): an exam locked by the admin, and the share code its owner gives to other teachers.
        'site_exam_share' => [
            'columns' => [
                'exam_id' => 'INTEGER NOT NULL',
                'locked' => 'SMALLINT NOT NULL DEFAULT 0',
                'code_hash' => "VARCHAR(255) NOT NULL DEFAULT ''",
                'updated_at' => '{DATETIME} NOT NULL',
                'updated_by' => "VARCHAR(191) NOT NULL DEFAULT ''",
            ],
            'primary' => 'exam_id',
        ],
        // Which teacher asked to open which exam of someone else, and whether the owner or the admin let them.
        'site_exam_access' => [
            'columns' => [
                'exam_id' => 'INTEGER NOT NULL',
                'email' => 'VARCHAR(191) NOT NULL',
                'status' => 'VARCHAR(10) NOT NULL',
                'how' => 'VARCHAR(10) NOT NULL',
                'note' => "VARCHAR(300) NOT NULL DEFAULT ''",
                'asked_at' => '{DATETIME} NOT NULL',
                'decided_at' => '{DATETIME} NULL',
                'decided_by' => "VARCHAR(191) NOT NULL DEFAULT ''",
            ],
            'primary' => 'exam_id, email',
            'keys' => ['site_exam_access_email' => 'email'],
        ],
        // Teachers' earnings: their share of each exam fee paid for an exam they made ('earn'), taken back when it is refunded ('back').
        'site_earnings' => [
            'columns' => [
                'order_id' => 'VARCHAR(24) NOT NULL',
                'kind' => 'VARCHAR(6) NOT NULL',
                'email' => 'VARCHAR(191) NOT NULL',
                'exam_id' => 'INTEGER NOT NULL',
                'student' => 'VARCHAR(191) NOT NULL',
                'student_name' => "VARCHAR(200) NOT NULL DEFAULT ''",
                'paid_paise' => 'INTEGER NOT NULL',
                'percent' => 'INTEGER NOT NULL',
                'share_paise' => 'INTEGER NOT NULL',
                'earned_at' => '{DATETIME} NOT NULL',
                'created_at' => '{DATETIME} NOT NULL',
            ],
            'primary' => 'order_id, kind',
            'keys' => ['site_earnings_email' => 'email, earned_at'],
        ],
        // Teachers' payouts: asked for by the teacher, approved (or not) and paid by the admin by UPI or bank transfer.
        'site_payouts' => [
            'columns' => [
                'id' => 'VARCHAR(24) NOT NULL',
                'email' => 'VARCHAR(191) NOT NULL',
                'amount_paise' => 'BIGINT NOT NULL',
                'method' => 'VARCHAR(10) NOT NULL',
                'upi' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'account_name' => "VARCHAR(150) NOT NULL DEFAULT ''",
                'account_number' => "VARCHAR(40) NOT NULL DEFAULT ''",
                'ifsc' => "VARCHAR(20) NOT NULL DEFAULT ''",
                'bank' => "VARCHAR(100) NOT NULL DEFAULT ''",
                'status' => 'VARCHAR(10) NOT NULL',
                'note' => "VARCHAR(300) NOT NULL DEFAULT ''",
                'admin_note' => "VARCHAR(300) NOT NULL DEFAULT ''",
                'reference' => "VARCHAR(60) NOT NULL DEFAULT ''",
                'requested_at' => '{DATETIME} NOT NULL',
                'decided_at' => '{DATETIME} NULL',
                'decided_by' => "VARCHAR(191) NOT NULL DEFAULT ''",
                'paid_at' => '{DATETIME} NULL',
            ],
            'primary' => 'id',
            'keys' => ['site_payouts_email' => 'email', 'site_payouts_status' => 'status'],
        ],
    ];
}

/* The tables that hold the website's data (site_meta only keeps the database's own notes). */
const DB_DATA_TABLES = ['site_students', 'site_exams', 'site_questions', 'site_attempts', 'site_messages', 'site_registrations',
                        'site_certificates', 'site_replies', 'site_products', 'site_orders', 'site_payment_claims',
                        'site_school_items', 'site_groups', 'site_group_members', 'site_staff', 'site_notices', 'site_inbox', 'site_inbox_read',
                        'site_parents', 'site_library', 'site_wallets', 'site_wallet_tx', 'site_auto_log', 'site_feedback',
                        'site_signins', 'site_trusted', 'site_refunds', 'site_slides', 'site_chats',
                        'site_exam_share', 'site_exam_access', 'site_earnings', 'site_payouts'];

/* The SQL that makes the tables, one statement per item. */
function db_schema($driver) {
    $types = [
        'mysql' => ['{DATETIME}' => 'DATETIME', '{LONGTEXT}' => 'MEDIUMTEXT'],
        'pgsql' => ['{DATETIME}' => 'TIMESTAMP(0)', '{LONGTEXT}' => 'TEXT'],
        'sqlite' => ['{DATETIME}' => 'TEXT', '{LONGTEXT}' => 'TEXT'],
    ][$driver];
    $out = [];
    foreach (db_tables() as $table => $t) {
        $lines = [];
        foreach ($t['columns'] as $name => $type) {
            $lines[] = '  ' . $name . ' ' . strtr($type, $types);
        }
        $lines[] = '  PRIMARY KEY (' . $t['primary'] . ')';
        if ($driver === 'mysql') {
            foreach ($t['keys'] ?? [] as $key => $cols) {
                $lines[] = '  KEY ' . $key . ' (' . $cols . ')';
            }
        }
        if (!empty($t['foreign'])) {
            $lines[] = '  ' . $t['foreign'];
        }
        $out[] = "CREATE TABLE IF NOT EXISTS $table (\n" . implode(",\n", $lines) . "\n)" .
                 ($driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci' : '');
        if ($driver !== 'mysql') {
            foreach ($t['keys'] ?? [] as $key => $cols) {
                $out[] = "CREATE INDEX IF NOT EXISTS $key ON $table ($cols)";
            }
        }
    }
    return $out;
}

/* The tables as one SQL file (database/student2_exam_portal.<driver>.sql in the project). */
function db_schema_file($driver) {
    $head = [
        'mysql' => "-- MySQL / MariaDB. In cPanel → phpMyAdmin: choose the database, then Import this file.\n" .
                   "-- (The website makes these tables by itself the first time it connects: importing is optional.)\n" .
                   "SET NAMES utf8mb4;\n",
        'pgsql' => "-- PostgreSQL: psql -d student2_exam_portal -f student2_exam_portal.pgsql.sql\n" .
                   "-- (The website makes these tables by itself the first time it connects: importing is optional.)\n",
    ][$driver];
    return "-- Student Cart Online: the website's database \"" . DB_NAME . "\" (html_site/site-db.php).\n" .
           "-- Made by db_schema('$driver'): change the tables there, then write this file again.\n" .
           $head . "\n" . implode(";\n\n", db_schema($driver)) . ";\n";
}

/* --------------------------------------------------------------- connecting ---- */

const DB_SETTING_KEYS = ['db_driver', 'db_host', 'db_port', 'db_name', 'db_user', 'db_password'];
const DB_SAVED = 'database-settings.php';   // a private copy, used when a new zip replaced contact-settings.php

/* Which database the settings name (or, when they name none, the private copy of the last one used). */
function db_config($settings = null) {
    $settings = $settings ?? contact_settings();
    if (trim((string) ($settings['db_name'] ?? '')) === '') {
        $settings = db_saved_settings() + $settings;
    }
    $name = trim((string) ($settings['db_name'] ?? ''));
    if ($name !== '') {
        $driver = ($settings['db_driver'] ?? '') === 'pgsql' ? 'pgsql' : 'mysql';
        return [
            'driver' => $driver, 'name' => $name,
            'host' => trim((string) ($settings['db_host'] ?? '')) ?: 'localhost',
            'port' => preg_replace('/\D/', '', (string) ($settings['db_port'] ?? '')),
            'user' => (string) ($settings['db_user'] ?? ''), 'password' => (string) ($settings['db_password'] ?? ''),
        ];
    }
    $dir = contact_storage_dir();
    return ['driver' => 'sqlite', 'name' => DB_NAME, 'file' => $dir ? $dir . '/' . DB_NAME . '.sqlite' : null];
}

function db_saved_settings() {
    $dir = contact_storage_dir();
    $saved = $dir && is_file($dir . '/' . DB_SAVED) ? include $dir . '/' . DB_SAVED : null;
    return is_array($saved) ? array_intersect_key($saved, array_flip(DB_SETTING_KEYS)) : [];
}

/* Keeps the private copy of a database's settings in step (after it worked). */
function db_remember($cfg) {
    $dir = contact_storage_dir();
    if (!$dir || $cfg['driver'] === 'sqlite') {
        return;
    }
    $keep = ['db_driver' => $cfg['driver'], 'db_host' => $cfg['host'], 'db_port' => $cfg['port'], 'db_name' => $cfg['name'],
             'db_user' => $cfg['user'], 'db_password' => $cfg['password']];
    if (db_saved_settings() != $keep) {
        $file = $dir . '/' . DB_SAVED;
        @file_put_contents($file, "<?php\n// The website's database (a copy of contact-settings.php, written by site-db.php).\nreturn " .
                                  var_export($keep, true) . ";\n", LOCK_EX);
        @chmod($file, 0600);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
    }
}

function db_describe($cfg) {
    if ($cfg['driver'] === 'sqlite') {
        return 'the database file contact-messages/' . basename((string) $cfg['file']);
    }
    return DB_DRIVERS[$cfg['driver']] . ' database “' . $cfg['name'] . '” on ' . $cfg['host'] . ($cfg['port'] !== '' ? ':' . $cfg['port'] : '');
}

/* Opens the database (throws DbUnavailable when it cannot). Does not make the tables. */
function db_connect($cfg) {
    if (!class_exists('PDO') || !in_array($cfg['driver'], PDO::getAvailableDrivers(), true)) {
        throw new DbUnavailable('PHP cannot use ' . DB_DRIVERS[$cfg['driver']] . ' on this server (the pdo_' . $cfg['driver'] .
                                ' extension is missing: turn it on in cPanel → Select PHP Version → Extensions).');
    }
    $options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_TIMEOUT => 10];
    try {
        if ($cfg['driver'] === 'sqlite') {
            if (!$cfg['file']) {
                throw new DbUnavailable('There is no private folder for the database file (contact-messages could not be made).');
            }
            $pdo = new PDO('sqlite:' . $cfg['file'], null, null, $options);
            $pdo->exec('PRAGMA foreign_keys = ON');
            @chmod($cfg['file'], 0600);
        } elseif ($cfg['driver'] === 'mysql') {
            $options[PDO::MYSQL_ATTR_FOUND_ROWS] = true;    // an UPDATE that changes nothing still counts its row
            $options[PDO::MYSQL_ATTR_INIT_COMMAND] = "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci";
            $pdo = new PDO('mysql:host=' . $cfg['host'] . ($cfg['port'] !== '' ? ';port=' . $cfg['port'] : '') .
                           ';dbname=' . $cfg['name'] . ';charset=utf8mb4', $cfg['user'], $cfg['password'], $options);
        } else {
            $pdo = new PDO('pgsql:host=' . $cfg['host'] . ($cfg['port'] !== '' ? ';port=' . $cfg['port'] : '') .
                           ';dbname=' . $cfg['name'], $cfg['user'], $cfg['password'], $options);
            $pdo->exec("SET client_encoding TO 'UTF8'");
        }
    } catch (PDOException $e) {
        throw new DbUnavailable(db_describe($cfg) . ' cannot be opened: ' . $e->getMessage());
    }
    return $pdo;
}

/* The website's database, opened once per request (tables made, and old files copied in, the first time). */
function db($set = null) {
    static $pdo = null;
    if ($set !== null) {
        $pdo = $set ?: null;
        return $pdo;
    }
    if ($pdo === null) {
        $cfg = db_config();
        $new = db_connect($cfg);
        db_prepare($new, true);
        db_remember($cfg);
        $pdo = $new;
    }
    return $pdo;
}

function db_driver($pdo = null) {
    return ($pdo ?: db())->getAttribute(PDO::ATTR_DRIVER_NAME);
}

/* Makes the tables when they are not there yet; then (when $import) copies the old files in. */
function db_prepare($pdo, $import) {
    try {
        $version = $pdo->query("SELECT value FROM site_meta WHERE name = 'schema'")->fetchColumn();
    } catch (PDOException $e) {
        $version = false;
    }
    if ($version !== false) {
        if ((int) $version < (int) DB_SCHEMA_VERSION) {
            db_upgrade($pdo, (int) $version);
        }
        return false;
    }
    try {
        foreach (db_schema(db_driver($pdo)) as $sql) {
            $pdo->exec($sql);
        }
    } catch (PDOException $e) {
        throw new DbUnavailable('The tables could not be made in ' . db_describe(db_config()) . ': ' . $e->getMessage());
    }
    try {
        db_tx(function ($pdo) use ($import) {
            db_insert('site_meta', ['name' => 'schema', 'value' => DB_SCHEMA_VERSION], $pdo);   // only one request gets past this
            db_insert('site_meta', ['name' => 'created', 'value' => date('Y-m-d H:i:s')], $pdo);
            if ($import) {
                db_import_files($pdo);
            }
        }, $pdo);
    } catch (PDOException $e) {
        if (!db_is_duplicate($e)) {
            throw $e;
        }
    }
    return true;
}

/* A database made by an older version of the website: adds the new tables (the others stay as they are). */
function db_upgrade($pdo, $from = 0) {
    try {
        foreach (db_schema(db_driver($pdo)) as $sql) {
            $pdo->exec($sql);                            // CREATE … IF NOT EXISTS: tables that are there are left alone
        }
        db_add_new_columns($pdo);
        if ($from > 0 && $from < 10) {
            // 10: each attempt is paid and a retest is offered, so exams left at the old default of
            // one attempt allow any number (the admin can set a limit again in the exam's settings).
            $pdo->exec('UPDATE site_exams SET attempts_allowed = 0 WHERE attempts_allowed = 1');
        }
        if ($from > 0 && $from < 16) {
            db_clean_question_marks($pdo);
        }
        db_meta_set('schema', DB_SCHEMA_VERSION, $pdo);
    } catch (PDOException $e) {
        throw new DbUnavailable('The new tables could not be made in ' . db_describe(db_config()) . ': ' . $e->getMessage());
    }
}

/*
 * 16: a paper imported with its answers marked left them where students see them: a ✓ by the right option,
 * "Ans: (b)" after the question. They are taken out (the answer is kept, or found from them when it was missing).
 */
function db_clean_question_marks($pdo) {
    require_once __DIR__ . '/exam-store.php';
    foreach (db_all('SELECT * FROM site_questions', [], $pdo) as $r) {
        $q = db_question_from_row($r);
        $answer = $q['answer'] === null ? '' : ($q['type'] === 'fill_blank' ? (string) $q['answer'] : (string) ($q['options'][(int) $q['answer']] ?? ''));
        list($new) = exam_question_from_item(['type' => $q['type'], 'question' => $q['text'], 'options' => $q['type'] === 'mcq' ? $q['options'] : [],
            'answer' => $answer, 'explanation' => $q['explanation'], 'marks' => $q['marks']], true);
        if (!$new || ($q['answer'] !== null && $new['answer'] === null)) {
            continue;                                    // left as it is: the admin can edit it
        }
        $row = db_question_row((int) $r['exam_id'], 0, ['id' => $r['id'], 'type' => $q['type'], 'marks' => $q['marks'], 'page' => $q['page'],
                                                         'level' => $q['level'], 'topic' => $q['topic']] + $new);
        $changes = [];
        foreach (['question', 'options', 'answer', 'explanation'] as $k) {
            if ((string) $row[$k] !== (string) $r[$k]) {
                $changes[$k] = $row[$k];
            }
        }
        if ($changes) {
            db_update('site_questions', $changes, ['exam_id' => (int) $r['exam_id'], 'id' => (string) $r['id']], $pdo);
        }
    }
}

/* The columns a table has now, in the database. */
function db_columns_of($pdo, $table) {
    $driver = db_driver($pdo);
    if ($driver === 'sqlite') {
        return array_column($pdo->query("PRAGMA table_info($table)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    }
    $st = $pdo->prepare($driver === 'mysql'
        ? 'SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = ?'
        : 'SELECT column_name FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ?');
    $st->execute([$table]);
    return array_map('strtolower', $st->fetchAll(PDO::FETCH_COLUMN));
}

/* Columns added in a later version (each has a DEFAULT, so the rows already there get it). */
function db_add_new_columns($pdo) {
    $types = ['mysql' => ['{DATETIME}' => 'DATETIME'], 'pgsql' => ['{DATETIME}' => 'TIMESTAMP(0)'], 'sqlite' => ['{DATETIME}' => 'TEXT']][db_driver($pdo)];
    foreach (db_tables() as $table => $t) {
        $have = db_columns_of($pdo, $table);
        foreach ($t['columns'] as $name => $type) {
            if (in_array($name, $have, true)) {
                continue;
            }
            try {
                $pdo->exec("ALTER TABLE $table ADD COLUMN $name " . strtr($type, $types));
            } catch (PDOException $e) {
                if (!in_array($name, db_columns_of($pdo, $table), true)) {   // not added by another request at the same moment
                    throw $e;
                }
            }
        }
    }
}

/* ------------------------------------------------------------------ helpers ---- */

/*
 * Runs $work($pdo) in one transaction and returns what it returns. Rows read with
 * db_for_update() stay locked until the end, so two requests cannot change them at once.
 */
function db_tx($work, $pdo = null) {
    $pdo = $pdo ?: db();
    static $depth = 0;
    if ($depth > 0) {
        return $work($pdo);
    }
    $sqlite = db_driver($pdo) === 'sqlite';
    $sqlite ? $pdo->exec('BEGIN IMMEDIATE') : $pdo->beginTransaction();
    $depth++;
    try {
        $result = $work($pdo);
        $sqlite ? $pdo->exec('COMMIT') : $pdo->commit();
        return $result;
    } catch (Throwable $e) {
        try {
            $sqlite ? $pdo->exec('ROLLBACK') : $pdo->rollBack();
        } catch (Throwable $ignored) {
        }
        throw $e;
    } finally {
        $depth--;
    }
}

/* Added to a SELECT inside db_tx() to lock the rows it reads (a database file is locked as a whole). */
function db_for_update($pdo = null) {
    return db_driver($pdo) === 'sqlite' ? '' : ' FOR UPDATE';
}

function db_run($sql, $params = [], $pdo = null) {
    site_rev_watch($sql);   // contact-storage.php: a change visitors see makes open pages update
    $st = ($pdo ?: db())->prepare($sql);
    $st->execute(array_map(function ($v) {
        return is_bool($v) ? (int) $v : $v;   // false would be sent as '', which MySQL (strict) and PostgreSQL refuse for a number
    }, array_values($params)));
    return $st;
}

function db_one($sql, $params = [], $pdo = null) {
    $row = db_run($sql, $params, $pdo)->fetch();
    return $row ?: null;
}

function db_all($sql, $params = [], $pdo = null) {
    return db_run($sql, $params, $pdo)->fetchAll();
}

function db_value($sql, $params = [], $pdo = null) {
    return db_run($sql, $params, $pdo)->fetchColumn();
}

const DB_TEXT_BYTES = 65535;           // the most a MySQL TEXT column holds
const DB_LONGTEXT_BYTES = 16777215;    // the most a MySQL MEDIUMTEXT column holds

/* Text cut to fit its column (a strict MySQL refuses text that is too long, and SQLite would keep text MySQL cannot take). */
function db_fit($table, $row) {
    static $sizes = [];
    if (!isset($sizes[$table])) {
        $sizes[$table] = [];
        foreach (db_tables()[$table]['columns'] as $name => $type) {
            if (preg_match('/CHAR\((\d+)\)/', $type, $m)) {
                $sizes[$table][$name] = (int) $m[1];                 // characters
            } elseif (strpos($type, '{LONGTEXT}') === 0) {
                $sizes[$table][$name] = -DB_LONGTEXT_BYTES;          // bytes (MySQL MEDIUMTEXT)
            } elseif (strpos($type, 'TEXT') === 0) {
                $sizes[$table][$name] = -DB_TEXT_BYTES;              // bytes (MySQL TEXT)
            }
        }
    }
    foreach ($row as $name => $value) {
        if (!isset($sizes[$table][$name]) || !is_string($value)) {
            continue;
        }
        $size = $sizes[$table][$name];
        if ($size < 0) {
            if (strlen($value) > -$size) {                           // cut on a whole letter, never inside one
                $row[$name] = function_exists('mb_strcut') ? mb_strcut($value, 0, -$size, 'UTF-8')
                                                           : preg_replace('/[\xC0-\xFF][\x80-\xBF]*$/', '', substr($value, 0, -$size));
            }
        } else {
            $row[$name] = function_exists('mb_substr') ? mb_substr($value, 0, $size) : substr($value, 0, $size);
        }
    }
    return $row;
}

function db_insert($table, $row, $pdo = null) {
    $row = db_fit($table, $row);
    $sql = 'INSERT INTO ' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (' .
           implode(', ', array_fill(0, count($row), '?')) . ')';
    return db_run($sql, $row, $pdo)->rowCount();
}

function db_update($table, $row, $where, $pdo = null) {
    $row = db_fit($table, $row);
    $set = implode(', ', array_map(function ($c) { return "$c = ?"; }, array_keys($row)));
    $cond = implode(' AND ', array_map(function ($c) { return "$c = ?"; }, array_keys($where)));
    return db_run("UPDATE $table SET $set WHERE $cond", array_merge(array_values($row), array_values($where)), $pdo)->rowCount();
}

function db_is_duplicate($e) {
    return $e instanceof PDOException && substr((string) $e->getCode(), 0, 2) === '23';
}

function db_now($time = null) {
    return date('Y-m-d H:i:s', $time ?? time());
}

/* A date written by the old files, as the database keeps it. */
function db_date_from($text) {
    $text = trim((string) $text);
    if (preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $text)) {
        return $text;
    }
    $t = strtotime($text);
    return db_now($t ?: time());
}

/*
 * A note in site_meta. A value longer than the column (255 characters: lists the admin saves, such as the
 * instructions, question groups and role permissions) is kept in parts: NAME, then NAME~1, NAME~2…
 */
const DB_META_PART = 255;

function db_meta($name, $pdo = null) {
    $v = db_value('SELECT value FROM site_meta WHERE name = ?', [$name], $pdo);
    if ($v === false) {
        return null;
    }
    $v = (string) $v;
    for ($i = 1; db_meta_len($v) >= DB_META_PART * $i; $i++) {
        $more = db_value('SELECT value FROM site_meta WHERE name = ?', [$name . '~' . $i], $pdo);
        if ($more === false) {
            break;
        }
        $v .= (string) $more;
    }
    return $v;
}

function db_meta_set($name, $value, $pdo = null) {
    $value = (string) $value;
    $parts = [];
    for ($at = 0, $len = db_meta_len($value); $at < $len || !$parts; $at += DB_META_PART) {
        $parts[] = function_exists('mb_substr') ? mb_substr($value, $at, DB_META_PART) : substr($value, $at, DB_META_PART);
    }
    foreach ($parts as $i => $part) {
        $key = $i ? $name . '~' . $i : $name;
        if (db_update('site_meta', ['value' => $part], ['name' => $key], $pdo) === 0 && db_value('SELECT COUNT(*) FROM site_meta WHERE name = ?', [$key], $pdo) == 0) {
            db_insert('site_meta', ['name' => $key, 'value' => $part], $pdo);
        }
    }
    for ($i = count($parts); db_run('DELETE FROM site_meta WHERE name = ?', [$name . '~' . $i], $pdo)->rowCount() > 0; $i++) {
    }
}

function db_meta_len($text) {
    return function_exists('mb_strlen') ? mb_strlen($text) : strlen($text);
}

/* How many rows each table has. */
function db_counts($pdo = null) {
    $out = [];
    foreach (DB_DATA_TABLES as $table) {
        $out[$table] = (int) db_value("SELECT COUNT(*) FROM $table", [], $pdo);
    }
    return $out;
}

/* -------------------------------------------------- rows ⇄ what the pages use ---- */

function db_student_from_row($r) {
    return [
        'email' => $r['email'], 'first_name' => $r['first_name'], 'last_name' => $r['last_name'], 'phone' => $r['phone'],
        'learner_type' => $r['learner_type'], 'board' => $r['board'], 'class_level' => $r['class_level'],
        'institution' => $r['institution'], 'guardian_email' => $r['guardian_email'],
        'password' => $r['password_hash'], 'created' => (string) $r['created_at'], 'section' => (string) ($r['section'] ?? ''),
        'subject' => (string) ($r['subject'] ?? ''), 'chapter' => (string) ($r['chapter'] ?? ''),
        'id_code' => (string) ($r['id_code'] ?? ''),
    ];
}

function db_student_row($s) {
    return [
        'email' => strtolower((string) $s['email']), 'first_name' => (string) ($s['first_name'] ?? ''),
        'last_name' => (string) ($s['last_name'] ?? ''), 'phone' => (string) ($s['phone'] ?? ''),
        'learner_type' => (string) ($s['learner_type'] ?? ''), 'board' => (string) ($s['board'] ?? ''),
        'class_level' => (string) ($s['class_level'] ?? ''), 'institution' => (string) ($s['institution'] ?? ''),
        'guardian_email' => (string) ($s['guardian_email'] ?? ''), 'password_hash' => (string) ($s['password'] ?? ''),
        'reset_hash' => null, 'reset_until' => null, 'created_at' => db_date_from($s['created'] ?? ''),
        'section' => (string) ($s['section'] ?? ''), 'subject' => (string) ($s['subject'] ?? ''),
        'chapter' => (string) ($s['chapter'] ?? ''), 'id_code' => (string) ($s['id_code'] ?? ''),
    ];
}

function db_exam_row($e) {
    return [
        'id' => (int) $e['id'], 'title' => (string) $e['title'], 'subject' => (string) $e['subject'],
        'class_level' => (string) $e['class_level'], 'chapter' => (string) ($e['chapter'] ?? ''),
        'description' => (string) $e['description'], 'duration_minutes' => (int) $e['duration'], 'pass_percent' => (int) $e['pass_percent'],
        'attempts_allowed' => (int) $e['attempts'], 'questions_per_attempt' => (int) $e['per_attempt'],
        'shuffle_questions' => $e['shuffle'] ? 1 : 0, 'shuffle_options' => $e['shuffle_options'] ? 1 : 0,
        'negative_marks' => round((float) $e['negative'], 2), 'show_answers' => $e['show_answers'] ? 1 : 0,
        'published' => $e['published'] ? 1 : 0, 'created_at' => db_date_from($e['created'] ?? ''),
        'lock_screen' => 1, 'lock_limit' => max(0, (int) ($e['lock_limit'] ?? 3)),
        'group_ids' => implode(',', array_map('intval', (array) ($e['groups'] ?? []))),
        'board' => (string) ($e['board'] ?? ''), 'fee_paise' => max(-1, (int) ($e['fee_paise'] ?? -1)),
        'one_by_one' => ($e['one_by_one'] ?? true) ? 1 : 0,
        'owner' => strtolower(substr((string) ($e['owner'] ?? ''), 0, 191)),
    ];
}

function db_exam_from_row($r, $questions) {
    return [
        'id' => (int) $r['id'], 'title' => $r['title'], 'subject' => $r['subject'], 'class_level' => $r['class_level'],
        'chapter' => (string) ($r['chapter'] ?? ''), 'description' => $r['description'], 'duration' => (int) $r['duration_minutes'], 'pass_percent' => (int) $r['pass_percent'],
        'attempts' => (int) $r['attempts_allowed'], 'per_attempt' => (int) $r['questions_per_attempt'],
        'shuffle' => (bool) $r['shuffle_questions'], 'shuffle_options' => (bool) $r['shuffle_options'],
        'negative' => (float) $r['negative_marks'], 'show_answers' => (bool) $r['show_answers'],
        'published' => (bool) $r['published'], 'questions' => $questions, 'created' => (string) $r['created_at'],
        'lock' => true,   // every exam runs in full screen (the old per-exam choice is gone)
        'lock_limit' => (int) ($r['lock_limit'] ?? 3),
        'groups' => array_values(array_filter(array_map('intval', explode(',', (string) ($r['group_ids'] ?? ''))))),
        'board' => (string) ($r['board'] ?? ''), 'fee_paise' => (int) ($r['fee_paise'] ?? -1),
        'one_by_one' => (bool) ($r['one_by_one'] ?? 1),
        'owner' => strtolower((string) ($r['owner'] ?? '')),   // Exam Vault: '' = the main admin's
    ];
}

function db_question_row($examId, $i, $q) {
    return [
        'exam_id' => (int) $examId, 'id' => (string) $q['id'], 'sort_order' => $i + 1, 'question_type' => (string) $q['type'],
        'question' => (string) $q['text'], 'options' => json_encode(array_values((array) ($q['options'] ?? [])), JSON_UNESCAPED_UNICODE),
        'answer' => (string) $q['answer'], 'explanation' => (string) ($q['explanation'] ?? ''),
        'marks' => (int) ($q['marks'] ?? 1), 'page' => (string) ($q['page'] ?? ''),
        'level' => (string) ($q['level'] ?? ''), 'topic' => (string) ($q['topic'] ?? ''),
    ];
}

function db_question_from_row($r) {
    $type = $r['question_type'];
    return [
        'id' => $r['id'], 'type' => $type, 'text' => $r['question'], 'options' => json_decode($r['options'], true) ?: [],
        'answer' => (string) $r['answer'] === '' ? null : ($type === 'fill_blank' ? (string) $r['answer'] : (int) $r['answer']),
        'explanation' => $r['explanation'], 'marks' => (int) $r['marks'], 'page' => $r['page'],
        'level' => (string) ($r['level'] ?? ''), 'topic' => (string) ($r['topic'] ?? ''),
    ];
}

function db_attempt_row($a) {
    $done = ($a['status'] ?? '') === 'done';
    return [
        'id' => (string) $a['id'], 'exam_id' => (int) $a['exam_id'], 'exam_title' => (string) $a['exam_title'],
        'email' => strtolower((string) $a['email']), 'name' => (string) $a['name'], 'status' => (string) $a['status'],
        'started' => (int) $a['started'], 'deadline' => (int) $a['deadline'],
        'submitted' => $done ? (int) $a['submitted'] : null,
        'negative_marks' => round((float) $a['negative'], 2), 'pass_percent' => (int) $a['pass_percent'],
        'show_answers' => !empty($a['show_answers']) ? 1 : 0,
        'questions' => json_encode(array_values((array) $a['questions']), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'answers' => json_encode((object) (array) $a['answers'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'score' => $done ? round((float) $a['score'], 2) : null, 'total_marks' => $done ? (int) $a['total'] : null,
        'correct' => $done ? (int) $a['correct'] : null, 'wrong' => $done ? (int) $a['wrong'] : null,
        'unanswered' => $done ? (int) $a['unanswered'] : null, 'percentage' => $done ? round((float) $a['percent'], 1) : null,
        'passed' => $done ? (!empty($a['passed']) ? 1 : 0) : null, 'note' => $done ? (string) ($a['note'] ?? '') : null,
        'lock_screen' => !empty($a['lock']) ? 1 : 0, 'lock_limit' => max(0, (int) ($a['lock_limit'] ?? 0)),
        'leaves' => max(0, (int) ($a['leaves'] ?? 0)),
        'lock_state' => empty($a['lock_state']) ? '' : json_encode($a['lock_state'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        'one_by_one' => !empty($a['one_by_one']) ? 1 : 0, 'position' => max(0, (int) ($a['position'] ?? 0)),
        'try_number' => max(1, (int) ($a['try_number'] ?? 1)), 'order_id' => (string) ($a['order_id'] ?? ''),
        'q_times' => empty($a['q_times']) ? null : json_encode($a['q_times'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
    ];
}

function db_attempt_from_row($r) {
    $a = [
        'id' => $r['id'], 'exam_id' => (int) $r['exam_id'], 'exam_title' => $r['exam_title'], 'email' => $r['email'],
        'name' => $r['name'], 'started' => (int) $r['started'], 'deadline' => (int) $r['deadline'],
        'negative' => (float) $r['negative_marks'], 'pass_percent' => (int) $r['pass_percent'],
        'show_answers' => (bool) $r['show_answers'], 'questions' => json_decode($r['questions'], true) ?: [],
        'answers' => json_decode($r['answers'], true) ?: [], 'status' => $r['status'],
        'lock' => !empty($r['lock_screen']), 'lock_limit' => (int) ($r['lock_limit'] ?? 0), 'leaves' => (int) ($r['leaves'] ?? 0),
        'lock_state' => json_decode((string) ($r['lock_state'] ?? ''), true) ?: [],
        'one_by_one' => !empty($r['one_by_one']), 'position' => (int) ($r['position'] ?? 0),
        'try_number' => (int) ($r['try_number'] ?? 1), 'order_id' => (string) ($r['order_id'] ?? ''),
        'q_times' => json_decode((string) ($r['q_times'] ?? ''), true) ?: [],
    ];
    if ($r['status'] === 'done') {
        $a += [
            'submitted' => (int) $r['submitted'], 'score' => (float) $r['score'], 'total' => (int) $r['total_marks'],
            'correct' => (int) $r['correct'], 'wrong' => (int) $r['wrong'], 'unanswered' => (int) $r['unanswered'],
            'percent' => (float) $r['percentage'], 'passed' => (bool) $r['passed'], 'note' => (string) $r['note'],
        ];
    }
    return $a;
}

/* ------------------------------------------------ messages and registrations ---- */

/* The columns of each kind, in the order of MESSAGE_HEADER / REGISTRATION_HEADER. */
const FORM_COLUMNS = [
    'messages' => ['site_messages', ['created_at', 'name', 'email', 'phone', 'topic', 'message']],
    'registrations' => ['site_registrations', ['created_at', 'first_name', 'last_name', 'email', 'phone', 'learner_type',
                                               'board', 'class_level', 'institution', 'guardian_email']],
];

/* The id the admin pages gave a line of the old CSV files (kept, so "answered" marks carry over). */
function db_row_id($cells) {
    return substr(hash('sha256', implode("\x1f", $cells)), 0, 24);
}

function form_sequence() {
    return (int) floor(microtime(true) * 1000);
}

/* Saves a contact message or a registration: $cells in the order of its header, the date first. Returns its id (or false). */
function form_save($kind, $cells, $pdo = null) {
    list($table, $columns) = FORM_COLUMNS[$kind];
    $seq = max(form_sequence(), (int) db_value("SELECT MAX(seq) FROM $table", [], $pdo) + 1);   // always after the last one
    $row = ['id' => bin2hex(random_bytes(12)), 'seq' => $seq] + array_combine($columns, array_map('strval', array_pad(array_values($cells), count($columns), '')));
    $row['created_at'] = db_date_from($row['created_at']);
    if ($kind === 'registrations') {
        $row['email'] = strtolower($row['email']);
    }
    return db_insert($table, $row, $pdo) === 1 ? $row['id'] : false;   // the new row's id
}

/* All messages or registrations, newest first: [['id' => …, 'c' => [cells], 'answered' => bool], …]. */
function form_rows($kind) {
    list($table, $columns) = FORM_COLUMNS[$kind];
    $extra = $kind === 'messages' ? ', answered_at' : '';
    $rows = [];
    foreach (db_all("SELECT id, " . implode(', ', $columns) . "$extra FROM $table ORDER BY seq DESC, id DESC") as $r) {
        $cells = [];
        foreach ($columns as $c) {
            $cells[] = (string) $r[$c];
        }
        $rows[] = ['id' => $r['id'], 'c' => $cells, 'answered' => !empty($r['answered_at'])];
    }
    return $rows;
}

function form_row_delete($kind, $id) {
    return db_run('DELETE FROM ' . FORM_COLUMNS[$kind][0] . ' WHERE id = ?', [(string) $id])->rowCount() > 0;
}

function form_mark_answered($id, $answered) {
    return db_update('site_messages', ['answered_at' => $answered ? db_now() : null], ['id' => (string) $id]) > 0;
}

function form_registration_listed($email) {
    return (bool) db_value('SELECT 1 FROM site_registrations WHERE email = ?', [strtolower($email)]);
}

/* A spreadsheet (CSV) of all messages or registrations, oldest first, as the old files were. */
function form_csv_download($kind, $rows = null) {
    $out = fopen('php://output', 'w');
    fputcsv($out, $kind === 'messages' ? MESSAGE_HEADER : REGISTRATION_HEADER, ',', '"', '\\');
    foreach (array_reverse($rows ?? form_rows($kind)) as $row) {
        fputcsv($out, array_map('form_csv_safe', $row['c']), ',', '"', '\\');
    }
    fclose($out);
}

/* ------------------------------------------------- moving data into a database ---- */

function db_plain($v) {
    $v = (string) $v;
    return $v !== '' && $v[0] === "'" ? substr($v, 1) : $v;   // undo the spreadsheet formula guard of the old files
}

function db_read_json($file) {
    $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
    return is_array($data) ? $data : [];
}

function db_read_csv($file) {
    $rows = [];
    if (is_file($file) && ($fh = fopen($file, 'r'))) {
        fgetcsv($fh, null, ',', '"', '\\');
        while (($row = fgetcsv($fh, null, ',', '"', '\\')) !== false) {
            if ($row !== [null]) {
                $rows[] = $row;
            }
        }
        fclose($fh);
    }
    return $rows;
}

/*
 * Copies what the website kept in files before it had a database. Runs once, inside the
 * transaction that makes the database. Returns how many rows were copied.
 */
function db_import_files($pdo) {
    require_once __DIR__ . '/exam-store.php';
    $dir = contact_storage_dir();
    if (!$dir) {
        return 0;
    }
    $count = 0;
    $students = db_read_json($dir . '/students.json');
    foreach ((array) ($students['students'] ?? []) as $email => $s) {
        if (is_array($s) && filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $count += db_insert('site_students', db_student_row(['email' => $email] + $s), $pdo);
        }
    }
    $exams = db_read_json($dir . '/exams.json');
    $next = (int) ($exams['next'] ?? 1);
    foreach ((array) ($exams['exams'] ?? []) as $id => $e) {
        if (!is_array($e) || (int) $id < 1) {
            continue;
        }
        $e = ['id' => (int) $id] + $e + exam_defaults();
        $count += db_insert('site_exams', db_exam_row($e), $pdo);
        foreach (array_values((array) $e['questions']) as $i => $q) {
            db_insert('site_questions', db_question_row($e['id'], $i, $q), $pdo);
        }
        $next = max($next, (int) $id + 1);
    }
    foreach (glob($dir . '/attempts/*.json') ?: [] as $file) {
        $a = db_read_json($file);
        if (preg_match('/^[a-f0-9]{20}$/', (string) ($a['id'] ?? '')) && isset($a['exam_id'], $a['email'], $a['status'])) {
            $a += ['answers' => [], 'questions' => [], 'exam_title' => '', 'name' => '', 'negative' => 0, 'pass_percent' => 0];
            $count += db_insert('site_attempts', db_attempt_row($a), $pdo);
            $next = max($next, (int) $a['exam_id'] + 1);
        }
    }
    db_meta_set('next_exam_id', $next, $pdo);
    $answered = db_read_json($dir . '/admin-state.json')['answered'] ?? [];
    foreach (FORM_COLUMNS as $kind => list($table, $columns)) {
        $seen = [];
        foreach (db_read_csv($dir . '/' . $kind . '.csv') as $i => $line) {
            $line = array_pad($line, count($columns), '');
            $id = db_row_id($line);
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $row = ['id' => $id, 'seq' => $i + 1] + array_combine($columns, array_map('db_plain', array_slice($line, 0, count($columns))));
            $row['created_at'] = db_date_from($row['created_at']);
            if ($kind === 'messages') {
                $row['answered_at'] = isset($answered[$id]) ? db_now((int) $answered[$id]) : null;
            } else {
                $row['email'] = strtolower($row['email']);
            }
            $count += db_insert($table, $row, $pdo);
        }
    }
    db_meta_set('imported_files', db_now() . ' (' . $count . ' rows)', $pdo);
    return $count;
}

/* Copies every row of one database into another, empty one (when the admin moves to a new database). */
function db_copy($from, $to) {
    return db_tx(function ($to) use ($from) {
        $count = 0;
        foreach (DB_DATA_TABLES as $table) {
            $st = $from->query("SELECT * FROM $table");
            while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                $count += db_insert($table, $row, $to);
            }
        }
        foreach (['next_exam_id', 'school_lists', 'question_groups', 'instructions', 'role_perms'] as $name) {   // the admin's own lists
            $value = db_meta($name, $from);
            if ($value !== null) {
                db_meta_set($name, $value, $to);
            }
        }
        db_meta_set('copied', db_now() . ' (' . $count . ' rows)', $to);
        return $count;
    }, $to);
}

/*
 * Moves the website to the database in $settings: opens it, makes the tables, and copies the
 * data in when it is empty (from the database used until now, or else from the old files).
 * Returns [true, what happened] or [false, why not].
 */
function db_move_to($settings) {
    $cfg = db_config($settings);
    try {
        $new = db_connect($cfg);
        db_prepare($new, false);
        $counts = db_counts($new);
        if (array_sum($counts) > 0) {
            return [true, 'The database already had data (' . db_count_text($counts) . '): the website now uses it as it is.'];
        }
        $old = null;
        try {
            $oldCfg = db_config();
            if ($oldCfg != $cfg) {
                $old = db_connect($oldCfg);
                db_prepare($old, true);
            }
        } catch (Throwable $e) {
            $old = null;
        }
        if ($old && array_sum(db_counts($old)) > 0) {
            db_copy($old, $new);
            return [true, 'The data was copied into the new database (' . db_count_text(db_counts($new)) . ').' . db_copy_module($old, $new)];
        }
        db_tx(function ($pdo) { db_import_files($pdo); }, $new);
        return [true, 'The database is ready (' . db_count_text(db_counts($new)) . ').'];
    } catch (DbUnavailable $e) {
        return [false, $e->getMessage()];
    } catch (PDOException $e) {
        return [false, 'The data could not be copied: ' . $e->getMessage()];
    }
}

/* The rows of Teacher Enterprise (tm_ tables, teacher-module-bridge.php) and of the withdrawal approvals
   (teacher_withdrawal_system.php) move to the new database too. */
function db_copy_module($old, $new) {
    $text = '';
    $bridge = __DIR__ . '/teacher-module-bridge.php';
    if (is_file($bridge)) {
        try {
            require_once $bridge;
            $rows = sco_tm_copy_tables($old, $new);
            $text .= $rows > 0 ? ' Teacher Enterprise: ' . $rows . ' rows copied.' : '';
        } catch (Throwable $e) {
            $text .= ' Teacher Enterprise’s rows could not be copied (' . $e->getMessage() . '): they are still in the old database.';
        }
    }
    $tws = __DIR__ . '/teacher_withdrawal_system.php';
    if (is_file($tws)) {
        try {
            if (!defined('TWS_LIBRARY')) {
                define('TWS_LIBRARY', true);     // its functions only: the page itself does not run
            }
            require_once $tws;
            $rows = tws_copy_tables($old, $new);
            $text .= $rows > 0 ? ' Withdrawal approvals: ' . $rows . ' rows copied.' : '';
        } catch (Throwable $e) {
            $text .= ' The withdrawal requests could not be copied (' . $e->getMessage() . '): they are still in the old database.';
        }
    }
    return $text;
}

/*
 * Copies every row of $tables (in that order: a table after the tables it points to) from $from into the same,
 * empty tables of $to, ids kept, in one transaction. On PostgreSQL the id counters then start after the copied ids.
 * Returns the number of rows copied.
 */
function db_copy_rows($from, $to, $tables) {
    $driver = $to->getAttribute(PDO::ATTR_DRIVER_NAME);
    $quote = function ($c) use ($driver) { return $driver === 'mysql' ? '`' . $c . '`' : '"' . $c . '"'; };
    $copied = 0;
    $to->beginTransaction();
    try {
        foreach ($tables as $table) {
            $st = $from->query("SELECT * FROM $table");
            $ins = null;
            $hasId = false;
            while ($row = $st->fetch(PDO::FETCH_ASSOC)) {
                if ($ins === null) {
                    $cols = array_keys($row);
                    $hasId = in_array('id', $cols, true);
                    $ins = $to->prepare("INSERT INTO $table (" . implode(', ', array_map($quote, $cols)) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')');
                }
                $ins->execute(array_values($row));
                $copied++;
            }
            if ($driver === 'pgsql' && $hasId) {
                $to->exec("SELECT setval(pg_get_serial_sequence('$table', 'id'), (SELECT MAX(id) FROM $table) + 1, false)");
            }
        }
        $to->commit();
    } catch (Throwable $e) {
        $to->rollBack();
        throw $e;
    }
    return $copied;
}

function db_count_text($counts) {
    $names = ['site_students' => 'students', 'site_exams' => 'exams', 'site_questions' => 'questions',
              'site_attempts' => 'exam attempts', 'site_messages' => 'messages', 'site_registrations' => 'registrations',
              'site_certificates' => 'certificates', 'site_products' => 'shop items', 'site_orders' => 'orders'];
    $out = [];
    foreach ($names as $table => $name) {
        $out[] = (int) ($counts[$table] ?? 0) . ' ' . $name;
    }
    return implode(', ', $out);
}

/* ------------------------------------------- when the database cannot be used ---- */

set_exception_handler(function ($e) {
    error_log('Student Cart Online: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    $db = $e instanceof DbUnavailable || $e instanceof PDOException;
    $text = $db ? 'The website’s database cannot be reached at the moment. Please try again in a few minutes.'
                : 'Something went wrong on the server. Please try again in a few minutes.';
    if (!headers_sent()) {
        http_response_code($db ? 503 : 500);
        header('Cache-Control: no-store');
    }
    $json = false;
    foreach (headers_list() as $h) {
        $json = $json || stripos($h, 'Content-Type: application/json') === 0;
    }
    if ($json) {
        echo json_encode(['ok' => false, 'message' => $text]);
    } else {
        if (!headers_sent()) {
            header('Content-Type: text/html; charset=utf-8');
        }
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">',
             '<title>Please try again – Student Cart Online</title><link rel="stylesheet" href="assets/style.css"></head>',
             '<body><main class="section"><div class="container narrow"><div class="card"><h1>Please try again soon</h1><p>',
             htmlspecialchars($text), '</p><p><a class="btn btn-primary" href="index.html">Home page</a></p></div></div></main></body></html>';
    }
});
