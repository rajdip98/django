-- =====================================================================================
-- Student Cart Online (studentcartonline.in): the COMPLETE database, MySQL / MariaDB
-- Every table of the website, no data yet:
--   1. the website (students, exams, results, shop, wallet, teachers, earnings…): 34 statements
--   2. Teacher Enterprise (teachers' question vaults, exams, wallets, withdrawals, audit log): 23 tables, all starting with tm_
--   3. Withdrawal approvals (teacher_withdrawal_system.php: teachers ask, the admin approves and pays by UPI,
--      PhonePe, Google Pay or bank): 4 tables
-- =====================================================================================
-- Made by deploy/make_complete_sql.php from the website's own code: write it again after changing the tables.
-- Importing is optional: the website, Teacher Enterprise and the withdrawal page also make their tables by
-- themselves the first time. Import it into a NEW, EMPTY database.
--
-- HOW TO USE IT ON CPANEL
--  1. cPanel → MySQL® Databases → Create New Database, for example: studentcart
--     (cPanel adds your account name in front, e.g. youruser_studentcart).
--  2. Same page → Add New User: a user name and a strong password (write them down).
--     Then "Add User To Database": choose that user and database → ALL PRIVILEGES → Make Changes.
--  3. cPanel → phpMyAdmin → click the database on the left → Import → choose this file → Import.
--  4. Website admin (https://studentcartonline.in/admin.html) → Settings → Database:
--       Database: MySQL / MariaDB   Server: localhost   Port: 3306 (or empty)
--       Database name: youruser_studentcart   User: youruser_…   Password: the user's password
--     → Connect. The website copies its data (students, exams, results, orders, Teacher Enterprise…) into it.
--  The six safety triggers are at the very end. If your hosting does not allow triggers, phpMyAdmin stops
--  there with an error: everything above is already made, and the website works without them.
-- =====================================================================================

SET NAMES utf8mb4;
SET time_zone = '+00:00';
SET FOREIGN_KEY_CHECKS = 0;
SET SQL_MODE = 'NO_AUTO_VALUE_ON_ZERO';

-- -------------------------------------------------------------------------------------
-- site_meta: The database's own notes: its version (schema), when it was made, the next exam number.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_meta` (
  `name` VARCHAR(50) NOT NULL COMMENT 'schema, created, next_exam_id, copied…',
  `value` VARCHAR(255) NOT NULL COMMENT 'Its value',
  PRIMARY KEY (`name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='The database''s own notes: its version (schema), when it was made, the next exam number.';

INSERT IGNORE INTO `site_meta` (`name`, `value`) VALUES
('schema', '21');

-- -------------------------------------------------------------------------------------
-- site_students: Student accounts (register.php). Students log in with their email and password.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_students` (
  `email` VARCHAR(191) NOT NULL COMMENT 'Log-in email, in small letters',
  `first_name` VARCHAR(150) NOT NULL,
  `last_name` VARCHAR(150) NOT NULL,
  `phone` VARCHAR(40) NOT NULL,
  `learner_type` VARCHAR(20) NOT NULL COMMENT 'student, teacher, parent…',
  `board` VARCHAR(60) NOT NULL COMMENT 'CBSE, ICSE, WBBSE…',
  `class_level` VARCHAR(20) NOT NULL COMMENT 'Class, e.g. 10',
  `institution` VARCHAR(200) NOT NULL,
  `guardian_email` VARCHAR(254) NOT NULL COMMENT 'Parent / guardian email (optional)',
  `password_hash` VARCHAR(255) NOT NULL COMMENT 'The password, scrambled with password_hash() (never the password itself)',
  `reset_hash` CHAR(64) NULL COMMENT '"Forgot password" link (SHA-256 of its token)',
  `reset_until` BIGINT NULL COMMENT 'When that link stops working (Unix time)',
  `created_at` DATETIME NOT NULL,
  `section` VARCHAR(40) NOT NULL DEFAULT '',
  `subject` VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'The subject the student studies now (their exams are chosen by it)',
  `chapter` VARCHAR(150) NOT NULL DEFAULT '' COMMENT 'The chapter the student studies now',
  `id_code` VARCHAR(20) NOT NULL DEFAULT '' COMMENT 'The student''s ID number, kept when they change their email (empty: made from the email)',
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Student accounts (register.php). Students log in with their email and password.';

-- -------------------------------------------------------------------------------------
-- site_exams: Exams written in Admin → Exams.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_exams` (
  `id` INTEGER NOT NULL COMMENT 'Exam number (exam.php?id=…)',
  `title` VARCHAR(200) NOT NULL,
  `subject` VARCHAR(100) NOT NULL,
  `class_level` VARCHAR(40) NOT NULL,
  `chapter` VARCHAR(150) NOT NULL DEFAULT '' COMMENT 'Chapter (used on certificates)',
  `description` TEXT NOT NULL,
  `duration_minutes` INTEGER NOT NULL COMMENT 'Time allowed',
  `pass_percent` INTEGER NOT NULL COMMENT 'Percentage needed to pass',
  `attempts_allowed` INTEGER NOT NULL COMMENT '0 = any number',
  `questions_per_attempt` INTEGER NOT NULL COMMENT '0 = all questions',
  `shuffle_questions` SMALLINT NOT NULL COMMENT '1 = mixed order for each student',
  `shuffle_options` SMALLINT NOT NULL COMMENT '1 = options in mixed order',
  `negative_marks` DECIMAL(6,2) NOT NULL COMMENT 'Marks taken away for a wrong answer',
  `show_answers` SMALLINT NOT NULL COMMENT '1 = students see the right answers after the exam',
  `published` SMALLINT NOT NULL COMMENT '1 = open for students',
  `created_at` DATETIME NOT NULL,
  `lock_screen` SMALLINT NOT NULL DEFAULT 1 COMMENT '1 = the exam runs in full screen; leaving it is counted',
  `lock_limit` INTEGER NOT NULL DEFAULT 3 COMMENT 'The exam is sent by itself after leaving this many times (0 = only counted)',
  `group_ids` VARCHAR(500) NOT NULL DEFAULT '',
  `board` VARCHAR(60) NOT NULL DEFAULT '' COMMENT 'CBSE, TBSE… (empty: for every board)',
  `fee_paise` INTEGER NOT NULL DEFAULT -1 COMMENT 'Fee for each attempt in paise (-1 = the site''s exam fee, 0 = free)',
  `one_by_one` SMALLINT NOT NULL DEFAULT 1 COMMENT '1 = one question at a time',
  `owner` VARCHAR(191) NOT NULL DEFAULT '' COMMENT 'Exam Vault: the email of the teacher who made it (empty: the main admin); only they and the admins open it',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Exams written in Admin → Exams.';

-- -------------------------------------------------------------------------------------
-- site_questions: The questions of each exam.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_questions` (
  `exam_id` INTEGER NOT NULL COMMENT 'site_exams.id',
  `id` VARCHAR(20) NOT NULL COMMENT 'Question id inside the exam',
  `sort_order` INTEGER NOT NULL COMMENT 'Position in the exam',
  `question_type` VARCHAR(20) NOT NULL COMMENT 'mcq, true_false or fill_blank',
  `question` TEXT NOT NULL,
  `options` TEXT NOT NULL COMMENT 'The choices (JSON list)',
  `answer` VARCHAR(300) NOT NULL COMMENT 'Right option number, or the right text (several separated by |)',
  `explanation` TEXT NOT NULL,
  `marks` INTEGER NOT NULL,
  `page` VARCHAR(40) NOT NULL COMMENT 'Page of the PDF it came from',
  `level` VARCHAR(10) NOT NULL DEFAULT '',
  `topic` VARCHAR(100) NOT NULL DEFAULT '',
  PRIMARY KEY (`exam_id`, `id`),
  KEY `site_questions_order` (`exam_id`, `sort_order`),
  FOREIGN KEY (exam_id) REFERENCES site_exams (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='The questions of each exam.';

-- -------------------------------------------------------------------------------------
-- site_attempts: Every exam a student started or finished, with the questions they got and their answers.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_attempts` (
  `id` CHAR(20) NOT NULL COMMENT 'Attempt id (exam.php?result=…)',
  `exam_id` INTEGER NOT NULL,
  `exam_title` VARCHAR(200) NOT NULL,
  `email` VARCHAR(191) NOT NULL,
  `name` VARCHAR(301) NOT NULL,
  `status` VARCHAR(10) NOT NULL COMMENT 'running or done',
  `started` BIGINT NOT NULL COMMENT 'Unix time',
  `deadline` BIGINT NOT NULL COMMENT 'Unix time',
  `submitted` BIGINT NULL COMMENT 'Unix time',
  `negative_marks` DECIMAL(6,2) NOT NULL,
  `pass_percent` INTEGER NOT NULL,
  `show_answers` SMALLINT NOT NULL,
  `questions` MEDIUMTEXT NOT NULL COMMENT 'The questions as given to the student (JSON)',
  `answers` MEDIUMTEXT NOT NULL COMMENT 'The student''s answers (JSON)',
  `score` DECIMAL(10,2) NULL,
  `total_marks` INTEGER NULL,
  `correct` INTEGER NULL,
  `wrong` INTEGER NULL,
  `unanswered` INTEGER NULL,
  `percentage` DECIMAL(5,1) NULL COMMENT 'Score in %',
  `passed` SMALLINT NULL COMMENT '1 = passed',
  `note` VARCHAR(255) NULL COMMENT 'e.g. "time ran out"',
  `lock_screen` SMALLINT NOT NULL DEFAULT 0 COMMENT '1 = taken in full screen',
  `lock_limit` INTEGER NOT NULL DEFAULT 0 COMMENT 'Leaves allowed before it is sent by itself (0 = no limit)',
  `leaves` INTEGER NOT NULL DEFAULT 0 COMMENT 'Times the student left full screen, the tab or the window',
  `lock_state` VARCHAR(2000) NOT NULL DEFAULT '' COMMENT 'When they left and came back (JSON)',
  `one_by_one` SMALLINT NOT NULL DEFAULT 0 COMMENT '1 = one question at a time',
  `position` INTEGER NOT NULL DEFAULT 0 COMMENT 'The question the student is on (0 = the first)',
  `try_number` INTEGER NOT NULL DEFAULT 1 COMMENT '1 = first attempt, 2 = first retest…',
  `order_id` VARCHAR(24) NOT NULL DEFAULT '' COMMENT 'The paid exam fee (site_orders.id) this attempt used',
  `q_times` TEXT NULL COMMENT 'Seconds on each question, and when each was answered (JSON; Admin → Online Exam → Exam timing)',
  PRIMARY KEY (`id`),
  KEY `site_attempts_student` (`email`, `exam_id`),
  KEY `site_attempts_done` (`status`, `submitted`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Every exam a student started or finished, with the questions they got and their answers.';

-- -------------------------------------------------------------------------------------
-- site_messages: Messages sent with the contact page form.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_messages` (
  `id` VARCHAR(24) NOT NULL,
  `seq` BIGINT NOT NULL COMMENT 'Running number',
  `created_at` DATETIME NOT NULL,
  `name` VARCHAR(100) NOT NULL,
  `email` VARCHAR(254) NOT NULL,
  `phone` VARCHAR(40) NOT NULL,
  `topic` VARCHAR(100) NOT NULL,
  `message` TEXT NOT NULL,
  `answered_at` DATETIME NULL COMMENT 'When the admin marked it answered (empty: waiting)',
  PRIMARY KEY (`id`),
  KEY `site_messages_seq` (`seq`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Messages sent with the contact page form.';

-- -------------------------------------------------------------------------------------
-- site_registrations: Every registration form sent (a copy, kept even if the account is removed).
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_registrations` (
  `id` VARCHAR(24) NOT NULL,
  `seq` BIGINT NOT NULL COMMENT 'Running number',
  `created_at` DATETIME NOT NULL,
  `first_name` VARCHAR(150) NOT NULL,
  `last_name` VARCHAR(150) NOT NULL,
  `email` VARCHAR(191) NOT NULL,
  `phone` VARCHAR(40) NOT NULL,
  `learner_type` VARCHAR(20) NOT NULL,
  `board` VARCHAR(60) NOT NULL,
  `class_level` VARCHAR(20) NOT NULL,
  `institution` VARCHAR(200) NOT NULL,
  `guardian_email` VARCHAR(254) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `site_registrations_email` (`email`),
  KEY `site_registrations_seq` (`seq`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Every registration form sent (a copy, kept even if the account is removed).';

-- -------------------------------------------------------------------------------------
-- site_certificates: Certificates (Admin → Certificates). Anyone can check one at certificate.php with its code.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_certificates` (
  `code` VARCHAR(20) NOT NULL COMMENT 'Certificate number, e.g. SCO-7K3M-Q9XP',
  `email` VARCHAR(191) NOT NULL COMMENT 'Student''s email (it shows in their account)',
  `name` VARCHAR(200) NOT NULL,
  `title` VARCHAR(120) NOT NULL COMMENT 'e.g. Certificate of Merit',
  `line` VARCHAR(400) NOT NULL COMMENT 'e.g. "for outstanding performance in"',
  `course` VARCHAR(200) NOT NULL COMMENT 'Exam, course or event',
  `score` VARCHAR(80) NOT NULL COMMENT 'Grade or rank (older certificates)',
  `issued_on` VARCHAR(10) NOT NULL COMMENT 'Date (YYYY-MM-DD)',
  `design` VARCHAR(20) NOT NULL COMMENT 'classic, modern…',
  `signer` VARCHAR(100) NOT NULL,
  `signer_role` VARCHAR(100) NOT NULL,
  `attempt_id` VARCHAR(20) NULL COMMENT 'site_attempts.id when made from a result',
  `exam_id` INTEGER NULL COMMENT 'site_exams.id',
  `revoked_at` DATETIME NULL COMMENT 'When it was cancelled (empty: valid)',
  `created_at` DATETIME NOT NULL,
  `class_level` VARCHAR(40) NOT NULL DEFAULT '',
  `subject` VARCHAR(100) NOT NULL DEFAULT '',
  `chapter` VARCHAR(150) NOT NULL DEFAULT '',
  `marks` VARCHAR(40) NOT NULL DEFAULT '',
  `percent` VARCHAR(12) NOT NULL DEFAULT '',
  `message` VARCHAR(600) NOT NULL DEFAULT '' COMMENT 'Short message for the student (written by the AI or the admin)',
  `ai_name` VARCHAR(20) NOT NULL DEFAULT '' COMMENT 'Gemini or Claude when the AI wrote the wording',
  `owner` VARCHAR(191) NOT NULL DEFAULT '' COMMENT 'The teacher who made it by hand (empty: the main admin); other teachers do not see it',
  PRIMARY KEY (`code`),
  KEY `site_certificates_email` (`email`),
  KEY `site_certificates_attempt` (`attempt_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Certificates (Admin → Certificates). Anyone can check one at certificate.php with its code.';

-- -------------------------------------------------------------------------------------
-- site_replies: Replies to contact messages: the AI's drafts and the emails sent.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_replies` (
  `id` VARCHAR(24) NOT NULL,
  `message_id` VARCHAR(24) NOT NULL COMMENT 'site_messages.id',
  `created_at` DATETIME NOT NULL,
  `status` VARCHAR(10) NOT NULL COMMENT 'draft, sent or failed',
  `source` VARCHAR(10) NOT NULL COMMENT 'ai or admin',
  `ai_name` VARCHAR(20) NOT NULL,
  `category` VARCHAR(30) NOT NULL COMMENT 'exam, account, payment, complaint…',
  `need` VARCHAR(300) NOT NULL COMMENT 'What the person needs, in one line (by the AI)',
  `needs_human` SMALLINT NOT NULL COMMENT '1 = the AI said a person must answer',
  `subject` VARCHAR(200) NOT NULL,
  `body` TEXT NOT NULL,
  `error` VARCHAR(300) NOT NULL,
  `sent_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  KEY `site_replies_message` (`message_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Replies to contact messages: the AI''s drafts and the emails sent.';

-- -------------------------------------------------------------------------------------
-- site_products: Shop items: e-books, notes, question banks and video courses (Admin → Shop, Admin → Video courses).
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_products` (
  `id` VARCHAR(20) NOT NULL,
  `kind` VARCHAR(20) NOT NULL COMMENT 'ebook, notes, questionbank or video',
  `title` VARCHAR(200) NOT NULL,
  `description` TEXT NOT NULL,
  `class_level` VARCHAR(40) NOT NULL DEFAULT '',
  `subject` VARCHAR(100) NOT NULL DEFAULT '',
  `price_paise` INTEGER NOT NULL COMMENT 'Price in paise (4900 = ₹49)',
  `file_name` VARCHAR(200) NOT NULL COMMENT 'Name the buyer''s download gets',
  `file_path` VARCHAR(255) NOT NULL COMMENT 'Stored file in contact-messages/shop/files (outside public_html)',
  `file_size` BIGINT NOT NULL COMMENT 'Bytes',
  `pages` VARCHAR(20) NOT NULL DEFAULT '',
  `published` SMALLINT NOT NULL COMMENT '1 = on sale',
  `cover` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'Cover photo in contact-messages/shop/covers ('''' = none)',
  `duration_minutes` INTEGER NOT NULL DEFAULT 0 COMMENT 'Running time of a video course, in minutes (30–180)',
  `sort_order` INTEGER NOT NULL COMMENT 'Smaller first in the shop',
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Shop items: e-books, notes, question banks and video courses (Admin → Shop, Admin → Video courses).';

-- -------------------------------------------------------------------------------------
-- site_orders: Shop orders and exam fees. The download or exam opens only when the payment is approved (by the admin, by the AI when every check passed, from the wallet, or online when Razorpay or PhonePe confirms it).
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_orders` (
  `id` VARCHAR(24) NOT NULL COMMENT 'Order id (order.php?id=…; shown as SC-XXXXXXXX)',
  `product_id` VARCHAR(20) NOT NULL COMMENT 'site_products.id (exam:N = the fee of exam N)',
  `product_title` VARCHAR(200) NOT NULL,
  `email` VARCHAR(191) NOT NULL,
  `name` VARCHAR(200) NOT NULL,
  `amount_paise` INTEGER NOT NULL COMMENT 'Amount in paise',
  `status` VARCHAR(20) NOT NULL COMMENT 'awaiting_payment, submitted, approved, rejected or refunded',
  `utr` VARCHAR(40) NOT NULL COMMENT 'The 12-digit UPI reference number the buyer sent',
  `paid_from` VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'Buyer''s UPI ID or bank name (optional)',
  `screenshot` VARCHAR(80) NOT NULL COMMENT 'Payment screenshot in contact-messages/shop/shots',
  `submitted_at` DATETIME NULL,
  `ai_verdict` VARCHAR(20) NOT NULL COMMENT 'ok, suspicious, fake or unchecked (the AI''s look at the screenshot)',
  `ai_notes` VARCHAR(1000) NOT NULL COMMENT 'What the AI and the UTR rules found',
  `ai_name` VARCHAR(20) NOT NULL,
  `admin_note` VARCHAR(500) NOT NULL COMMENT 'Note or reason sent to the buyer',
  `decided_at` DATETIME NULL,
  `downloads` INTEGER NOT NULL COMMENT 'Times downloaded',
  `created_at` DATETIME NOT NULL,
  `admin_mail` VARCHAR(10) NOT NULL DEFAULT '' COMMENT 'The email asking the admins to check the UTR: sent, failed or none',
  `shot_hash` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'SHA-256 of the screenshot (the same picture cannot pay for two orders)',
  `decided_by` VARCHAR(10) NOT NULL DEFAULT '' COMMENT 'admin, ai (approved by the AI when every check passed), wallet or online (paid through the payment gateway)',
  `ai_checks` VARCHAR(2000) NOT NULL DEFAULT '' COMMENT 'The checks for approval by the AI, one per line (✓ passed, ✗ failed)',
  `pay_method` VARCHAR(10) NOT NULL DEFAULT '' COMMENT 'How it was paid: empty = UPI with the UTR, wallet, or online (Razorpay or PhonePe: see gw_via)',
  `gw_link` VARCHAR(40) NOT NULL DEFAULT '' COMMENT 'The Razorpay payment link, or the PhonePe merchant order id, made for this order',
  `gw_url` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'The page the buyer pays on',
  `gw_until` BIGINT NOT NULL DEFAULT 0 COMMENT 'When that payment page expires (Unix time)',
  `gw_payment` VARCHAR(40) NOT NULL DEFAULT '' COMMENT 'The Razorpay payment ID or PhonePe transaction ID that paid the order',
  `refunded_paise` INTEGER NOT NULL DEFAULT 0 COMMENT 'Money given back, in paise (to the wallet or the bank)',
  `reminded` SMALLINT NOT NULL DEFAULT 0 COMMENT '1 = the AI automation reminded the buyer to pay',
  `gw_via` VARCHAR(12) NOT NULL DEFAULT '' COMMENT 'The payment gateway of gw_link: razorpay or phonepe (instamojo: older orders)',
  PRIMARY KEY (`id`),
  KEY `site_orders_email` (`email`),
  KEY `site_orders_utr` (`utr`),
  KEY `site_orders_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Shop orders and exam fees. The download or exam opens only when the payment is approved (by the admin, by the AI when every check passed, from the wallet, or online when Razorpay or PhonePe confirms it).';

-- -------------------------------------------------------------------------------------
-- site_wallets: The wallet (Admin → Wallet): what each student has in it.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_wallets` (
  `email` VARCHAR(191) NOT NULL COMMENT 'site_students.email',
  `balance_paise` BIGINT NOT NULL COMMENT 'Money in the wallet, in paise (10000 = ₹100)',
  `updated_at` DATETIME NOT NULL,
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='The wallet (Admin → Wallet): what each student has in it.';

-- -------------------------------------------------------------------------------------
-- site_wallet_tx: Every change to a wallet: money added, spent, given back or changed by the admin.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_wallet_tx` (
  `id` VARCHAR(40) NOT NULL COMMENT 'The time it was made (microseconds, in hex) and random letters, so the ids sort oldest to newest',
  `email` VARCHAR(191) NOT NULL,
  `amount_paise` BIGINT NOT NULL COMMENT 'Paise added (+) or taken (−)',
  `balance_paise` BIGINT NOT NULL COMMENT 'What the wallet had after it',
  `kind` VARCHAR(12) NOT NULL COMMENT 'topup, purchase, refund, reversal, bonus or adjust',
  `ref` VARCHAR(40) NOT NULL COMMENT 'The order (site_orders.id), if any',
  `note` VARCHAR(300) NOT NULL,
  `created_by` VARCHAR(191) NOT NULL COMMENT 'student, admin, ai, online, or the email of the teacher who did it',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `site_wallet_tx_email` (`email`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Every change to a wallet: money added, spent, given back or changed by the admin.';

-- -------------------------------------------------------------------------------------
-- site_refunds: Money given back for an order (Shop → Refunds & returns), asked for by the student or done by the admin or by itself.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_refunds` (
  `id` CHAR(20) NOT NULL COMMENT 'The time it was made (microseconds, in hex) and random letters',
  `order_id` VARCHAR(24) NOT NULL COMMENT 'site_orders.id',
  `email` VARCHAR(191) NOT NULL,
  `amount_paise` INTEGER NOT NULL,
  `reason` VARCHAR(20) NOT NULL COMMENT 'exam_cancelled, download, duplicate, admin or other',
  `message` VARCHAR(1000) NOT NULL COMMENT 'What the student wrote, or why it was made',
  `status` VARCHAR(12) NOT NULL COMMENT 'requested (waiting for the admin), waiting (the website looks again later), refunded, declined, fixed or manual (to pay back by hand)',
  `refund_to` VARCHAR(10) NOT NULL DEFAULT '' COMMENT 'wallet or bank',
  `gw_via` VARCHAR(12) NOT NULL DEFAULT '' COMMENT 'razorpay or phonepe (instamojo: older ones), for a refund to the bank',
  `gw_refund` VARCHAR(64) NOT NULL DEFAULT '' COMMENT 'The refund''s id at Razorpay, or the id this website gave it at PhonePe',
  `gw_state` VARCHAR(12) NOT NULL DEFAULT '' COMMENT 'pending, done or failed (refunds to the bank)',
  `note` VARCHAR(500) NOT NULL DEFAULT '',
  `auto` SMALLINT NOT NULL DEFAULT 0 COMMENT '1 = done by the website by itself',
  `created_at` DATETIME NOT NULL,
  `decided_at` DATETIME NULL,
  `decided_by` VARCHAR(191) NOT NULL DEFAULT '' COMMENT 'Who decided it',
  `checked_at` DATETIME NULL COMMENT 'When the bank refund was last asked about',
  PRIMARY KEY (`id`),
  KEY `site_refunds_order` (`order_id`),
  KEY `site_refunds_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Money given back for an order (Shop → Refunds & returns), asked for by the student or done by the admin or by itself.';

-- -------------------------------------------------------------------------------------
-- site_slides: The home page's sliders (Admin → Settings → Home page sliders).
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_slides` (
  `id` CHAR(20) NOT NULL,
  `kind` VARCHAR(10) NOT NULL COMMENT 'hero (a big slide at the top) or feature (a card in the features slider)',
  `category` VARCHAR(12) NOT NULL COMMENT 'exam, notice, notes, pdf, ebook, video or other',
  `title` VARCHAR(200) NOT NULL,
  `body` VARCHAR(1000) NOT NULL,
  `link` VARCHAR(300) NOT NULL COMMENT 'Where its button goes',
  `button` VARCHAR(60) NOT NULL,
  `icon` VARCHAR(16) NOT NULL COMMENT 'An emoji for a feature card',
  `image` VARCHAR(64) NOT NULL COMMENT 'The picture''s name in the private shop/slides folder',
  `sort_order` INTEGER NOT NULL,
  `published` SMALLINT NOT NULL COMMENT '1 = shown on the home page',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`),
  KEY `site_slides_kind` (`kind`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='The home page''s sliders (Admin → Settings → Home page sliders).';

-- -------------------------------------------------------------------------------------
-- site_chats: The "Ask us" chat on the website (chat.php; Admin → AI Assistant → Website chat).
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_chats` (
  `id` CHAR(24) NOT NULL COMMENT 'The chat''s random key (kept in the visitor''s browser tab)',
  `created_at` DATETIME NOT NULL,
  `updated_at` DATETIME NOT NULL,
  `page` VARCHAR(200) NOT NULL COMMENT 'The page the chat started on',
  `turns` MEDIUMTEXT NOT NULL COMMENT 'The conversation as JSON: [{"who": "you" (the visitor) or "ai", "text": …, "at": …}, …]',
  `asked` INTEGER NOT NULL COMMENT 'How many messages the visitor sent',
  `name` VARCHAR(100) NOT NULL COMMENT 'The name the visitor gave, if any',
  `email` VARCHAR(254) NOT NULL COMMENT 'The email address the visitor gave, if any',
  `phone` VARCHAR(40) NOT NULL COMMENT 'The phone number the visitor gave, if any',
  `message_id` VARCHAR(24) NOT NULL DEFAULT '' COMMENT 'site_messages.id: the chat saved for the team once the visitor left a phone number or email',
  `ai_name` VARCHAR(20) NOT NULL DEFAULT '' COMMENT 'Gemini or Claude: the AI that answered last',
  PRIMARY KEY (`id`),
  KEY `site_chats_time` (`updated_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='The "Ask us" chat on the website (chat.php; Admin → AI Assistant → Website chat).';

-- -------------------------------------------------------------------------------------
-- site_auto_log: What the AI automation did by itself (Admin → AI Automation → Activity).
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_auto_log` (
  `id` CHAR(20) NOT NULL,
  `created_at` DATETIME NOT NULL,
  `job` VARCHAR(20) NOT NULL COMMENT 'payments, close_exams, feedback, reminders, replies, digest, cleanup, assistant, paycheck (the automatic transaction check) or refunds',
  `status` VARCHAR(10) NOT NULL COMMENT 'ok, error or info',
  `title` VARCHAR(255) NOT NULL COMMENT 'What happened, in one line',
  `detail` TEXT NOT NULL COMMENT 'More about it',
  `ai_name` VARCHAR(20) NOT NULL DEFAULT '' COMMENT 'Gemini or Claude when an AI was asked',
  PRIMARY KEY (`id`),
  KEY `site_auto_log_time` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='What the AI automation did by itself (Admin → AI Automation → Activity).';

-- -------------------------------------------------------------------------------------
-- site_feedback: The AI's feedback for a student on a finished exam (shown with the result).
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_feedback` (
  `attempt_id` CHAR(20) NOT NULL COMMENT 'site_attempts.id',
  `email` VARCHAR(191) NOT NULL,
  `body` TEXT NOT NULL COMMENT 'The feedback',
  `ai_name` VARCHAR(20) NOT NULL,
  `emailed` SMALLINT NOT NULL COMMENT '1 = emailed to the student',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`attempt_id`),
  KEY `site_feedback_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='The AI''s feedback for a student on a finished exam (shown with the result).';

-- -------------------------------------------------------------------------------------
-- site_signins: The admin's sign-in history: passwords, emailed codes, trusted browsers and security changes (Settings → Security).
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_signins` (
  `id` CHAR(20) NOT NULL,
  `created_at` DATETIME NOT NULL,
  `who` VARCHAR(191) NOT NULL COMMENT 'owner (the main admin) or staff:email',
  `event` VARCHAR(20) NOT NULL COMMENT 'signed_in, password_wrong, code_sent, code_wrong, backup_used, trusted, tfa_on, …',
  `ok` SMALLINT NOT NULL COMMENT '1 = it went through',
  `ip` VARCHAR(45) NOT NULL DEFAULT '' COMMENT 'The internet address',
  `agent` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'The browser',
  `detail` VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `site_signins_who` (`who`, `created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='The admin''s sign-in history: passwords, emailed codes, trusted browsers and security changes (Settings → Security).';

-- -------------------------------------------------------------------------------------
-- site_trusted: Browsers an admin trusted for 30 days after typing the emailed code.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_trusted` (
  `id` CHAR(20) NOT NULL,
  `token_hash` CHAR(64) NOT NULL COMMENT 'SHA-256 of the browser''s secret (the secret itself is only in the browser''s cookie)',
  `who` VARCHAR(191) NOT NULL COMMENT 'owner or staff:email',
  `pw_tag` VARCHAR(64) NOT NULL COMMENT 'A tag of the password at the time: a new password ends the trust',
  `created_at` DATETIME NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `last_used` DATETIME NOT NULL,
  `ip` VARCHAR(45) NOT NULL DEFAULT '',
  `agent` VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (`id`),
  KEY `site_trusted_who` (`who`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Browsers an admin trusted for 30 days after typing the emailed code.';

-- -------------------------------------------------------------------------------------
-- site_payment_claims: UTRs and screenshots that paid for an order: each can pay for one order only.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_payment_claims` (
  `claim` VARCHAR(100) NOT NULL COMMENT 'utr:<12 digits>, shot:<SHA-256 of the screenshot>, gw:<Razorpay payment ID> or pp:<PhonePe transaction ID>',
  `order_id` VARCHAR(24) NOT NULL COMMENT 'site_orders.id',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`claim`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='UTRs and screenshots that paid for an order: each can pay for one order only.';

-- -------------------------------------------------------------------------------------
-- site_school_items: The lists in Admin → School: classes, sections and subjects.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_school_items` (
  `kind` VARCHAR(10) NOT NULL COMMENT 'class, section or subject',
  `name` VARCHAR(100) NOT NULL COMMENT 'The name shown (for example 9, A or Science)',
  `sort_order` INTEGER NOT NULL COMMENT 'Order in the list',
  PRIMARY KEY (`kind`, `name`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='The lists in Admin → School: classes, sections and subjects.';

-- -------------------------------------------------------------------------------------
-- site_groups: Student groups (Admin → School → Groups); an exam can be given to some groups only.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_groups` (
  `id` INTEGER NOT NULL,
  `name` VARCHAR(100) NOT NULL COMMENT 'The group''s name',
  `note` VARCHAR(255) NOT NULL COMMENT 'A note for the teachers',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Student groups (Admin → School → Groups); an exam can be given to some groups only.';

-- -------------------------------------------------------------------------------------
-- site_group_members: Who is in each group.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_group_members` (
  `group_id` INTEGER NOT NULL COMMENT 'site_groups.id',
  `email` VARCHAR(191) NOT NULL COMMENT 'site_students.email',
  PRIMARY KEY (`group_id`, `email`),
  KEY `site_group_members_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Who is in each group.';

-- -------------------------------------------------------------------------------------
-- site_staff: System admins, teachers and office staff who sign in to the admin with their email, and the parts each may use.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_staff` (
  `email` VARCHAR(191) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `phone` VARCHAR(40) NOT NULL,
  `subject` VARCHAR(100) NOT NULL,
  `role` VARCHAR(20) NOT NULL COMMENT 'admin, teacher, class_teacher, office or manager',
  `permissions` VARCHAR(500) NOT NULL COMMENT 'The parts of the admin they may use, comma separated',
  `password_hash` VARCHAR(255) NOT NULL COMMENT 'Their password, hashed (never stored as text)',
  `active` SMALLINT NOT NULL COMMENT '1 = may sign in, 0 = turned off',
  `created_at` DATETIME NOT NULL,
  `last_login` DATETIME NULL,
  `reset_hash` CHAR(64) NULL COMMENT 'SHA-256 of the emailed link to choose a password',
  `reset_until` BIGINT NULL COMMENT 'When that link stops working (Unix time)',
  `vault_hash` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'Exam Vault: their own password for opening exams, hashed (empty: not chosen yet)',
  `payout_upi` VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'Teacher earnings: the UPI ID their payouts go to',
  `payout_name` VARCHAR(150) NOT NULL DEFAULT '' COMMENT 'The name on their bank account',
  `payout_account` VARCHAR(40) NOT NULL DEFAULT '' COMMENT 'Their bank account number',
  `payout_ifsc` VARCHAR(20) NOT NULL DEFAULT '' COMMENT 'Its IFSC code',
  `payout_bank` VARCHAR(100) NOT NULL DEFAULT '' COMMENT 'The bank and branch',
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='System admins, teachers and office staff who sign in to the admin with their email, and the parts each may use.';

-- -------------------------------------------------------------------------------------
-- site_parents: Parents who sign in to the parent portal (parent.php); their children give this email as the parent's.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_parents` (
  `email` VARCHAR(191) NOT NULL,
  `name` VARCHAR(150) NOT NULL,
  `phone` VARCHAR(40) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL COMMENT 'Their password, hashed (empty until they choose it with the emailed link)',
  `active` SMALLINT NOT NULL COMMENT '1 = may sign in, 0 = turned off',
  `created_at` DATETIME NOT NULL,
  `last_login` DATETIME NULL,
  `reset_hash` CHAR(64) NULL COMMENT 'SHA-256 of the emailed link to choose a password',
  `reset_until` BIGINT NULL COMMENT 'When that link stops working (Unix time)',
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Parents who sign in to the parent portal (parent.php); their children give this email as the parent''s.';

-- -------------------------------------------------------------------------------------
-- site_library: The study library (library.php): PDFs of books, notes and question banks the teachers upload.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_library` (
  `id` CHAR(20) NOT NULL,
  `kind` VARCHAR(10) NOT NULL COMMENT 'book, notes or qbank',
  `title` VARCHAR(200) NOT NULL,
  `subject` VARCHAR(100) NOT NULL,
  `class_level` VARCHAR(20) NOT NULL,
  `description` TEXT NOT NULL,
  `file_name` VARCHAR(200) NOT NULL,
  `file_path` VARCHAR(100) NOT NULL COMMENT 'The PDF''s name in the private shop folder',
  `file_size` BIGINT NOT NULL COMMENT 'Size in bytes',
  `uploaded_by` VARCHAR(191) NOT NULL COMMENT 'The teacher or admin who uploaded it',
  `downloads` INTEGER NOT NULL COMMENT 'Times opened or downloaded',
  `published` SMALLINT NOT NULL COMMENT '1 = students see it',
  `created_at` DATETIME NOT NULL,
  `owner` VARCHAR(191) NOT NULL DEFAULT '' COMMENT 'The email of the teacher who uploaded it (empty: the main admin); other teachers do not see it',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='The study library (library.php): PDFs of books, notes and question banks the teachers upload.';

-- -------------------------------------------------------------------------------------
-- site_notices: The notice board (notices.php): notices, events, holidays and exam dates.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_notices` (
  `id` CHAR(20) NOT NULL,
  `kind` VARCHAR(10) NOT NULL COMMENT 'notice, event, holiday or exam',
  `title` VARCHAR(200) NOT NULL,
  `body` TEXT NOT NULL,
  `event_date` VARCHAR(10) NOT NULL COMMENT 'The day of the event (YYYY-MM-DD), or empty',
  `event_time` VARCHAR(10) NOT NULL,
  `place` VARCHAR(200) NOT NULL,
  `audience` VARCHAR(10) NOT NULL COMMENT 'all (everyone) or students (signed-in students only)',
  `pinned` SMALLINT NOT NULL COMMENT '1 = shown first',
  `author` VARCHAR(150) NOT NULL,
  `created_at` DATETIME NOT NULL,
  `owner` VARCHAR(191) NOT NULL DEFAULT '' COMMENT 'The email of the teacher who wrote it (empty: the main admin); only they and the admins change it',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='The notice board (notices.php): notices, events, holidays and exam dates.';

-- -------------------------------------------------------------------------------------
-- site_inbox: Messages from the teachers to students (My account → Messages, and by email).
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_inbox` (
  `id` CHAR(20) NOT NULL,
  `created_at` DATETIME NOT NULL,
  `sender` VARCHAR(150) NOT NULL,
  `to_kind` VARCHAR(10) NOT NULL COMMENT 'all, class, group or student',
  `to_value` VARCHAR(191) NOT NULL COMMENT 'The class ("9" or "9|A"), the group id or the student''s email',
  `subject` VARCHAR(200) NOT NULL,
  `body` TEXT NOT NULL,
  `emailed` INTEGER NOT NULL COMMENT 'How many students it was emailed to',
  `owner` VARCHAR(191) NOT NULL DEFAULT '' COMMENT 'The email of the teacher who sent it (empty: the main admin); other teachers do not see it',
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Messages from the teachers to students (My account → Messages, and by email).';

-- -------------------------------------------------------------------------------------
-- site_inbox_read: Which student has opened which message.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_inbox_read` (
  `message_id` CHAR(20) NOT NULL COMMENT 'site_inbox.id',
  `email` VARCHAR(191) NOT NULL COMMENT 'site_students.email',
  `read_at` DATETIME NOT NULL,
  PRIMARY KEY (`message_id`, `email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Which student has opened which message.';

-- -------------------------------------------------------------------------------------
-- site_exam_share: Exam sharing (Exam Vault): each exam's share code and the admin's lock.
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_exam_share` (
  `exam_id` INTEGER NOT NULL COMMENT 'site_exams.id',
  `locked` SMALLINT NOT NULL DEFAULT 0 COMMENT '1 = locked by the admin: nobody but its owner and the admins can open it',
  `code_hash` VARCHAR(255) NOT NULL DEFAULT '' COMMENT 'The share code, hashed (empty: none); a teacher who types it may read the exam',
  `updated_at` DATETIME NOT NULL,
  `updated_by` VARCHAR(191) NOT NULL DEFAULT '' COMMENT 'Who changed it last',
  PRIMARY KEY (`exam_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Exam sharing (Exam Vault): each exam''s share code and the admin''s lock.';

-- -------------------------------------------------------------------------------------
-- site_exam_access: Which teacher asked for, or may read, another person's exam (Exam Vault → Shared exams).
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_exam_access` (
  `exam_id` INTEGER NOT NULL COMMENT 'site_exams.id',
  `email` VARCHAR(191) NOT NULL COMMENT 'site_staff.email of the teacher',
  `status` VARCHAR(10) NOT NULL COMMENT 'pending (asked), open (may read it) or refused',
  `how` VARCHAR(10) NOT NULL COMMENT 'asked, code (typed the share code) or given (opened by its owner or an admin)',
  `note` VARCHAR(300) NOT NULL DEFAULT '' COMMENT 'Why they asked',
  `asked_at` DATETIME NOT NULL,
  `decided_at` DATETIME NULL,
  `decided_by` VARCHAR(191) NOT NULL DEFAULT '' COMMENT 'Who said yes or no',
  PRIMARY KEY (`exam_id`, `email`),
  KEY `site_exam_access_email` (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Which teacher asked for, or may read, another person''s exam (Exam Vault → Shared exams).';

-- -------------------------------------------------------------------------------------
-- site_earnings: Teacher earnings: the teacher's share of each paid exam fee (and the share taken back when a fee is given back).
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_earnings` (
  `order_id` VARCHAR(24) NOT NULL COMMENT 'site_orders.id of the exam fee',
  `kind` VARCHAR(6) NOT NULL COMMENT 'earn (the share) or back (taken back: the fee was given back)',
  `email` VARCHAR(191) NOT NULL COMMENT 'The teacher who made the exam (empty: the main admin''s exam, no share)',
  `exam_id` INTEGER NOT NULL COMMENT 'site_exams.id',
  `student` VARCHAR(191) NOT NULL COMMENT 'The student''s email',
  `student_name` VARCHAR(200) NOT NULL DEFAULT '',
  `paid_paise` INTEGER NOT NULL COMMENT 'The fee, in paise',
  `percent` INTEGER NOT NULL COMMENT 'The teacher''s share then, in %',
  `share_paise` INTEGER NOT NULL COMMENT 'The teacher''s share, in paise (negative: taken back)',
  `earned_at` DATETIME NOT NULL COMMENT 'When the fee was approved',
  `created_at` DATETIME NOT NULL,
  PRIMARY KEY (`order_id`, `kind`),
  KEY `site_earnings_email` (`email`, `earned_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Teacher earnings: the teacher''s share of each paid exam fee (and the share taken back when a fee is given back).';

-- -------------------------------------------------------------------------------------
-- site_payouts: Payouts the teachers ask for from their earnings (Admin → Teacher earnings).
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `site_payouts` (
  `id` VARCHAR(24) NOT NULL COMMENT 'Payout id',
  `email` VARCHAR(191) NOT NULL COMMENT 'site_staff.email',
  `amount_paise` BIGINT NOT NULL COMMENT 'Amount in paise',
  `method` VARCHAR(10) NOT NULL COMMENT 'upi or bank',
  `upi` VARCHAR(100) NOT NULL DEFAULT '',
  `account_name` VARCHAR(150) NOT NULL DEFAULT '',
  `account_number` VARCHAR(40) NOT NULL DEFAULT '',
  `ifsc` VARCHAR(20) NOT NULL DEFAULT '',
  `bank` VARCHAR(100) NOT NULL DEFAULT '',
  `status` VARCHAR(10) NOT NULL COMMENT 'requested, approved (left the wallet), paid, rejected (back in the wallet) or cancelled',
  `note` VARCHAR(300) NOT NULL DEFAULT '',
  `admin_note` VARCHAR(300) NOT NULL DEFAULT '' COMMENT 'The admin''s note for the teacher',
  `reference` VARCHAR(60) NOT NULL DEFAULT '' COMMENT 'The UTR or reference number of the money the admin sent',
  `requested_at` DATETIME NOT NULL,
  `decided_at` DATETIME NULL,
  `decided_by` VARCHAR(191) NOT NULL DEFAULT '',
  `paid_at` DATETIME NULL,
  PRIMARY KEY (`id`),
  KEY `site_payouts_email` (`email`),
  KEY `site_payouts_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci COMMENT='Payouts the teachers ask for from their earnings (Admin → Teacher earnings).';

-- -------------------------------------------------------------------------------------
-- 2. Teacher Enterprise (teacher_enterprise_module/includes/installer.php): tables starting with tm_
-- -------------------------------------------------------------------------------------
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS tm_teacher_profiles (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  external_user_id  VARCHAR(191)    NULL,
  name              VARCHAR(120)    NOT NULL,
  email             VARCHAR(191)    NOT NULL,
  phone             VARCHAR(20)     NULL,
  subject           VARCHAR(120)    NULL,
  password_hash     VARCHAR(255)    NULL COMMENT 'standalone sign-in only; NULL when the portal signs teachers in',
  status            ENUM('pending','active','suspended') NOT NULL DEFAULT 'pending',
  approved_by       VARCHAR(191)    NULL,
  approved_at       DATETIME        NULL,
  last_login_at     DATETIME        NULL,
  created_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_teacher_email (email),
  UNIQUE KEY uq_tm_teacher_external (external_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_students (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  external_user_id  VARCHAR(191)    NULL,
  name              VARCHAR(120)    NOT NULL,
  email             VARCHAR(191)    NOT NULL,
  password_hash     VARCHAR(255)    NULL COMMENT 'standalone (development) sign-in only',
  status            ENUM('active','blocked') NOT NULL DEFAULT 'active',
  registered_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_student_email (email),
  UNIQUE KEY uq_tm_student_external (external_user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_question_banks (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  teacher_id   BIGINT UNSIGNED NOT NULL,
  title        VARCHAR(160)    NOT NULL,
  subject      VARCHAR(120)    NULL,
  class_level  VARCHAR(40)     NULL,
  description  TEXT            NULL,
  status       ENUM('active','archived') NOT NULL DEFAULT 'active',
  created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_tm_bank_teacher (teacher_id),
  CONSTRAINT fk_tm_bank_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_questions (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  bank_id         BIGINT UNSIGNED NOT NULL,
  teacher_id      BIGINT UNSIGNED NOT NULL COMMENT 'owner = the teacher who uploaded it',
  qtype           ENUM('mcq','true_false','short_answer') NOT NULL DEFAULT 'mcq',
  question_text   TEXT            NOT NULL,
  options_json    TEXT            NULL COMMENT 'JSON array of option texts (mcq, true_false)',
  correct_answer  VARCHAR(500)    NOT NULL,
  explanation     TEXT            NULL,
  marks           DECIMAL(6,2)    NOT NULL DEFAULT 1.00,
  difficulty      ENUM('easy','medium','hard') NOT NULL DEFAULT 'medium',
  status          ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
  review_note     VARCHAR(500)    NULL,
  reviewed_by     VARCHAR(191)    NULL,
  reviewed_at     DATETIME        NULL,
  content_hash    CHAR(64)        NOT NULL COMMENT 'sha256 of the normalised question: stops the same question twice in one bank',
  deleted_at      DATETIME        NULL,
  created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_question_hash (bank_id, content_hash),
  KEY ix_tm_question_teacher (teacher_id),
  CONSTRAINT fk_tm_question_bank FOREIGN KEY (bank_id) REFERENCES tm_question_banks (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_question_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT ck_tm_question_marks CHECK (marks > 0 AND marks <= 100)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_access_requests (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  bank_id               BIGINT UNSIGNED NOT NULL,
  requester_teacher_id  BIGINT UNSIGNED NOT NULL,
  owner_teacher_id      BIGINT UNSIGNED NOT NULL,
  want_view             TINYINT(1)      NOT NULL DEFAULT 1,
  want_use              TINYINT(1)      NOT NULL DEFAULT 0,
  want_edit             TINYINT(1)      NOT NULL DEFAULT 0,
  want_download         TINYINT(1)      NOT NULL DEFAULT 0,
  duration_days         INT UNSIGNED    NULL COMMENT 'NULL = permanent',
  message               VARCHAR(500)    NULL,
  status                ENUM('pending','approved','rejected','cancelled') NOT NULL DEFAULT 'pending',
  pending_guard         TINYINT(1)      NULL DEFAULT 1,
  decided_by_type       ENUM('owner','admin') NULL,
  decided_by            VARCHAR(191)    NULL,
  decided_at            DATETIME        NULL,
  decision_note         VARCHAR(500)    NULL,
  created_at            DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_request_pending (bank_id, requester_teacher_id, pending_guard),
  KEY ix_tm_request_owner (owner_teacher_id, status),
  KEY ix_tm_request_requester (requester_teacher_id, status),
  CONSTRAINT fk_tm_request_bank FOREIGN KEY (bank_id) REFERENCES tm_question_banks (id) ON DELETE CASCADE,
  CONSTRAINT fk_tm_request_requester FOREIGN KEY (requester_teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_request_owner FOREIGN KEY (owner_teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT ck_tm_request_guard CHECK (pending_guard IS NULL OR pending_guard = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_question_permissions (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  bank_id             BIGINT UNSIGNED NOT NULL,
  grantee_teacher_id  BIGINT UNSIGNED NOT NULL,
  can_view            TINYINT(1)      NOT NULL DEFAULT 1,
  can_use_in_exam     TINYINT(1)      NOT NULL DEFAULT 0,
  can_edit            TINYINT(1)      NOT NULL DEFAULT 0,
  can_download        TINYINT(1)      NOT NULL DEFAULT 0,
  granted_by_type     ENUM('owner','admin') NOT NULL,
  granted_by          VARCHAR(191)    NOT NULL,
  request_id          BIGINT UNSIGNED NULL,
  starts_at           DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  expires_at          DATETIME        NULL COMMENT 'NULL = permanent',
  revoked_at          DATETIME        NULL,
  revoked_by          VARCHAR(191)    NULL,
  revoke_reason       VARCHAR(500)    NULL,
  created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_permission (bank_id, grantee_teacher_id),
  KEY ix_tm_permission_grantee (grantee_teacher_id),
  CONSTRAINT fk_tm_permission_bank FOREIGN KEY (bank_id) REFERENCES tm_question_banks (id) ON DELETE CASCADE,
  CONSTRAINT fk_tm_permission_grantee FOREIGN KEY (grantee_teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_permission_request FOREIGN KEY (request_id) REFERENCES tm_access_requests (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_question_locks (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  target_type   ENUM('bank','exam','teacher') NOT NULL,
  target_id     BIGINT UNSIGNED NOT NULL,
  reason        VARCHAR(500)    NULL,
  locked_by     VARCHAR(191)    NOT NULL,
  locked_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  unlocked_by   VARCHAR(191)    NULL,
  unlocked_at   DATETIME        NULL,
  active_guard  TINYINT(1)      NULL DEFAULT 1,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_lock_active (target_type, target_id, active_guard),
  CONSTRAINT ck_tm_lock_guard CHECK (active_guard IS NULL OR active_guard = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_teacher_exams (
  id                BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  teacher_id        BIGINT UNSIGNED NOT NULL,
  title             VARCHAR(160)    NOT NULL,
  description       TEXT            NULL,
  subject           VARCHAR(120)    NULL,
  class_level       VARCHAR(40)     NULL,
  price_paise       INT UNSIGNED    NOT NULL DEFAULT 1000,
  duration_minutes  INT UNSIGNED    NOT NULL DEFAULT 30,
  visibility        ENUM('private','published') NOT NULL DEFAULT 'private',
  status            ENUM('draft','pending','approved','rejected') NOT NULL DEFAULT 'draft',
  review_note       VARCHAR(500)    NULL,
  reviewed_by       VARCHAR(191)    NULL,
  reviewed_at       DATETIME        NULL,
  deleted_at        DATETIME        NULL,
  created_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_tm_exam_teacher (teacher_id),
  CONSTRAINT fk_tm_exam_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT ck_tm_exam_price CHECK (price_paise <= 10000000),
  CONSTRAINT ck_tm_exam_duration CHECK (duration_minutes BETWEEN 1 AND 600)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_exam_questions (
  exam_id      BIGINT UNSIGNED NOT NULL,
  question_id  BIGINT UNSIGNED NOT NULL,
  position     INT UNSIGNED    NOT NULL DEFAULT 0,
  added_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (exam_id, question_id),
  KEY ix_tm_examq_question (question_id),
  CONSTRAINT fk_tm_examq_exam FOREIGN KEY (exam_id) REFERENCES tm_teacher_exams (id) ON DELETE CASCADE,
  CONSTRAINT fk_tm_examq_question FOREIGN KEY (question_id) REFERENCES tm_questions (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_exam_payments (
  id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  exam_id              BIGINT UNSIGNED NOT NULL,
  student_id           BIGINT UNSIGNED NOT NULL,
  teacher_id           BIGINT UNSIGNED NOT NULL COMMENT 'owner of the exam when the payment was made',
  amount_paise         INT UNSIGNED    NOT NULL,
  currency             CHAR(3)         NOT NULL DEFAULT 'INR',
  provider             ENUM('upi','razorpay','phonepe','mock') NOT NULL,
  provider_order_id    VARCHAR(191)    NOT NULL,
  provider_payment_id  VARCHAR(191)    NULL,
  utr                  VARCHAR(40)     NULL COMMENT 'UPI transaction reference typed by the student',
  status               ENUM('created','pending_verification','success','failed','refunded') NOT NULL DEFAULT 'created',
  failure_reason       VARCHAR(255)    NULL,
  verified_by          VARCHAR(191)    NULL,
  verified_at          DATETIME        NULL,
  refunded_paise       INT UNSIGNED    NOT NULL DEFAULT 0,
  refunded_at          DATETIME        NULL,
  created_at           DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at           DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_payment_order (provider, provider_order_id),
  UNIQUE KEY uq_tm_payment_gateway_id (provider, provider_payment_id),
  UNIQUE KEY uq_tm_payment_utr (utr),
  KEY ix_tm_payment_exam_student (exam_id, student_id, status),
  KEY ix_tm_payment_teacher (teacher_id, status),
  CONSTRAINT fk_tm_payment_exam FOREIGN KEY (exam_id) REFERENCES tm_teacher_exams (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_payment_student FOREIGN KEY (student_id) REFERENCES tm_students (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_payment_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT ck_tm_payment_amount CHECK (amount_paise > 0 AND refunded_paise <= amount_paise)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_exam_attempts (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  exam_id            BIGINT UNSIGNED NOT NULL,
  student_id         BIGINT UNSIGNED NOT NULL,
  payment_id         BIGINT UNSIGNED NULL,
  question_ids_json  TEXT            NOT NULL,
  answers_json       TEXT            NULL,
  score              DECIMAL(8,2)    NULL,
  total              DECIMAL(8,2)    NULL,
  started_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  submitted_at       DATETIME        NULL,
  PRIMARY KEY (id),
  KEY ix_tm_attempt_exam (exam_id),
  KEY ix_tm_attempt_student (student_id),
  CONSTRAINT fk_tm_attempt_exam FOREIGN KEY (exam_id) REFERENCES tm_teacher_exams (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_attempt_student FOREIGN KEY (student_id) REFERENCES tm_students (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_attempt_payment FOREIGN KEY (payment_id) REFERENCES tm_exam_payments (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_commission_settings (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  scope                 ENUM('global','teacher','exam') NOT NULL DEFAULT 'global',
  scope_id              BIGINT UNSIGNED NOT NULL DEFAULT 0,
  teacher_bp            INT UNSIGNED    NULL COMMENT 'teacher share in basis points (3000 = 30 %)',
  default_price_paise   INT UNSIGNED    NULL,
  min_withdrawal_paise  INT UNSIGNED    NULL,
  is_current            TINYINT(1)      NULL DEFAULT 1,
  note                  VARCHAR(255)    NULL,
  created_by            VARCHAR(191)    NOT NULL,
  created_at            DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_setting_current (scope, scope_id, is_current),
  CONSTRAINT ck_tm_setting_bp CHECK (teacher_bp IS NULL OR teacher_bp <= 10000),
  CONSTRAINT ck_tm_setting_current CHECK (is_current IS NULL OR is_current = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_teacher_commissions (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  payment_id      BIGINT UNSIGNED NOT NULL,
  teacher_id      BIGINT UNSIGNED NOT NULL,
  exam_id         BIGINT UNSIGNED NOT NULL,
  kind            ENUM('credit','reversal') NOT NULL DEFAULT 'credit',
  gross_paise     INT             NOT NULL COMMENT 'student payment (or refunded part, negative for a reversal)',
  teacher_bp      INT UNSIGNED    NOT NULL,
  teacher_paise   INT             NOT NULL,
  platform_paise  INT             NOT NULL,
  wallet_txn_id   BIGINT UNSIGNED NULL,
  created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_commission_once (payment_id, kind),
  KEY ix_tm_commission_teacher (teacher_id, created_at),
  KEY ix_tm_commission_exam (exam_id),
  CONSTRAINT fk_tm_commission_payment FOREIGN KEY (payment_id) REFERENCES tm_exam_payments (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_commission_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_commission_exam FOREIGN KEY (exam_id) REFERENCES tm_teacher_exams (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_wallets (
  id                     BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  teacher_id             BIGINT UNSIGNED NOT NULL,
  balance_paise          BIGINT          NOT NULL DEFAULT 0,
  reserved_paise         BIGINT          NOT NULL DEFAULT 0,
  total_earned_paise     BIGINT          NOT NULL DEFAULT 0,
  total_withdrawn_paise  BIGINT          NOT NULL DEFAULT 0,
  total_adjusted_paise   BIGINT          NOT NULL DEFAULT 0,
  version                INT UNSIGNED    NOT NULL DEFAULT 0,
  created_at             DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at             DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_wallet_teacher (teacher_id),
  CONSTRAINT fk_tm_wallet_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT ck_tm_wallet_reserved CHECK (reserved_paise >= 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_wallet_transactions (
  id               BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  wallet_id        BIGINT UNSIGNED NOT NULL,
  teacher_id       BIGINT UNSIGNED NOT NULL,
  txn_type         ENUM('commission','commission_reversal','withdrawal_hold','withdrawal_release','withdrawal_payout','adjustment') NOT NULL,
  balance_change   BIGINT          NOT NULL,
  reserved_change  BIGINT          NOT NULL DEFAULT 0,
  balance_after    BIGINT          NOT NULL,
  reserved_after   BIGINT          NOT NULL,
  reference_type   VARCHAR(40)     NOT NULL,
  reference_id     BIGINT UNSIGNED NOT NULL,
  idempotency_key  VARCHAR(191)    NOT NULL,
  description      VARCHAR(255)    NOT NULL,
  created_by       VARCHAR(191)    NOT NULL,
  created_at       DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_wallet_txn_once (idempotency_key),
  KEY ix_tm_wallet_txn_wallet (wallet_id, id),
  KEY ix_tm_wallet_txn_ref (reference_type, reference_id),
  CONSTRAINT fk_tm_wallet_txn_wallet FOREIGN KEY (wallet_id) REFERENCES tm_wallets (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_wallet_txn_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_wallet_ledger (
  id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  txn_id        BIGINT UNSIGNED NOT NULL,
  account       VARCHAR(100)    NOT NULL,
  teacher_id    BIGINT UNSIGNED NULL,
  direction     ENUM('debit','credit') NOT NULL,
  amount_paise  BIGINT UNSIGNED NOT NULL,
  created_at    DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_tm_ledger_txn (txn_id),
  KEY ix_tm_ledger_account (account),
  CONSTRAINT fk_tm_ledger_txn FOREIGN KEY (txn_id) REFERENCES tm_wallet_transactions (id) ON DELETE RESTRICT,
  CONSTRAINT ck_tm_ledger_amount CHECK (amount_paise > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_payout_accounts (
  id                        BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  teacher_id                BIGINT UNSIGNED NOT NULL,
  method                    ENUM('upi','bank') NOT NULL,
  label                     VARCHAR(60)     NULL,
  upi_id                    VARCHAR(100)    NULL,
  account_holder            VARCHAR(120)    NULL,
  account_number_enc        TEXT            NULL,
  account_last4             CHAR(4)         NULL,
  ifsc                      CHAR(11)        NULL,
  bank_name                 VARCHAR(120)    NULL,
  is_default                TINYINT(1)      NOT NULL DEFAULT 0,
  status                    ENUM('active','removed') NOT NULL DEFAULT 'active',
  provider_fund_account_id  VARCHAR(100)    NULL,
  created_at                DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at                DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_tm_payout_account_teacher (teacher_id, status),
  CONSTRAINT fk_tm_payout_account_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_withdrawal_requests (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  teacher_id         BIGINT UNSIGNED NOT NULL,
  wallet_id          BIGINT UNSIGNED NOT NULL,
  payout_account_id  BIGINT UNSIGNED NOT NULL,
  amount_paise       BIGINT UNSIGNED NOT NULL,
  method             ENUM('upi','bank') NOT NULL,
  account_snapshot   VARCHAR(255)    NOT NULL COMMENT 'masked copy of the payout details at request time',
  status             ENUM('pending','approved','processing','paid','rejected','cancelled','failed') NOT NULL DEFAULT 'pending',
  teacher_note       VARCHAR(255)    NULL,
  admin_note         VARCHAR(500)    NULL,
  decided_by         VARCHAR(191)    NULL,
  decided_at         DATETIME        NULL,
  reference_id       VARCHAR(100)    NULL COMMENT 'UTR / bank reference of the transfer',
  paid_at            DATETIME        NULL,
  idempotency_key    VARCHAR(191)    NOT NULL,
  created_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_withdrawal_once (idempotency_key),
  KEY ix_tm_withdrawal_teacher (teacher_id, status),
  KEY ix_tm_withdrawal_status (status, created_at),
  CONSTRAINT fk_tm_withdrawal_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_withdrawal_wallet FOREIGN KEY (wallet_id) REFERENCES tm_wallets (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_withdrawal_account FOREIGN KEY (payout_account_id) REFERENCES tm_payout_accounts (id) ON DELETE RESTRICT,
  CONSTRAINT ck_tm_withdrawal_amount CHECK (amount_paise > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_payout_transactions (
  id                  BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  withdrawal_id       BIGINT UNSIGNED NOT NULL,
  provider            ENUM('manual','mock','razorpayx') NOT NULL,
  provider_payout_id  VARCHAR(191)    NULL,
  amount_paise        BIGINT UNSIGNED NOT NULL,
  status              ENUM('initiated','processing','success','failed') NOT NULL DEFAULT 'initiated',
  reference_id        VARCHAR(100)    NULL,
  operator            VARCHAR(191)    NOT NULL,
  confirmed_by        VARCHAR(191)    NULL,
  failure_reason      VARCHAR(255)    NULL,
  response_excerpt    VARCHAR(1000)   NULL,
  created_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_payout_provider_id (provider, provider_payout_id),
  KEY ix_tm_payout_withdrawal (withdrawal_id),
  CONSTRAINT fk_tm_payout_withdrawal FOREIGN KEY (withdrawal_id) REFERENCES tm_withdrawal_requests (id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_admin_audit_logs (
  id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  actor_type   ENUM('admin','teacher','student','system','service') NOT NULL,
  actor_id     VARCHAR(191)    NOT NULL,
  action       VARCHAR(60)     NOT NULL,
  target_type  VARCHAR(40)     NOT NULL,
  target_id    VARCHAR(64)     NOT NULL,
  details      TEXT            NULL,
  ip           VARCHAR(45)     NULL,
  user_agent   VARCHAR(255)    NULL,
  prev_hash    CHAR(64)        NOT NULL,
  entry_hash   CHAR(64)        NOT NULL,
  created_at   DATETIME        NOT NULL,
  PRIMARY KEY (id),
  KEY ix_tm_audit_action (action),
  KEY ix_tm_audit_target (target_type, target_id),
  KEY ix_tm_audit_actor (actor_type, actor_id),
  KEY ix_tm_audit_time (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_notifications (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  recipient_type  ENUM('admin','teacher') NOT NULL,
  recipient_id    BIGINT UNSIGNED NOT NULL DEFAULT 0,
  title           VARCHAR(160)    NOT NULL,
  body            VARCHAR(500)    NULL,
  link            VARCHAR(255)    NULL,
  read_at         DATETIME        NULL,
  created_at      DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY ix_tm_notification_recipient (recipient_type, recipient_id, read_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_webhook_events (
  id              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  provider        VARCHAR(20)     NOT NULL,
  event_id        VARCHAR(191)    NOT NULL,
  event_type      VARCHAR(60)     NOT NULL,
  payload_sha256  CHAR(64)        NOT NULL,
  status          ENUM('processed','ignored','error') NOT NULL DEFAULT 'processed',
  error           VARCHAR(255)    NULL,
  received_at     DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_tm_webhook_once (provider, event_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS tm_rate_limits (
  bucket        CHAR(64)     NOT NULL,
  window_start  INT UNSIGNED NOT NULL,
  hits          INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (bucket, window_start)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO tm_commission_settings (scope, scope_id, teacher_bp, default_price_paise, min_withdrawal_paise, is_current, note, created_by)
VALUES ('global', 0, 3000, 1000, 10000, 1, 'Default: teacher 30 %, platform 70 %', 'system:install');

CREATE INDEX ix_tm_teacher_status      ON tm_teacher_profiles (status, created_at);

CREATE INDEX ix_tm_bank_teacher_status ON tm_question_banks (teacher_id, status, updated_at);

CREATE INDEX ix_tm_bank_subject        ON tm_question_banks (subject, class_level);

CREATE INDEX ix_tm_question_status     ON tm_questions (status, created_at);

CREATE INDEX ix_tm_question_bank_list  ON tm_questions (bank_id, deleted_at, status);

CREATE INDEX ix_tm_question_difficulty ON tm_questions (difficulty);

CREATE INDEX ix_tm_permission_expiry   ON tm_question_permissions (expires_at, revoked_at);

CREATE INDEX ix_tm_request_status      ON tm_access_requests (status, created_at);

CREATE INDEX ix_tm_lock_target         ON tm_question_locks (target_type, target_id, locked_at);

CREATE INDEX ix_tm_exam_status         ON tm_teacher_exams (status, visibility, deleted_at);

CREATE INDEX ix_tm_payment_status_time ON tm_exam_payments (status, created_at);

CREATE INDEX ix_tm_payment_student     ON tm_exam_payments (student_id, created_at);

CREATE INDEX ix_tm_attempt_exam_time   ON tm_exam_attempts (exam_id, submitted_at);

CREATE INDEX ix_tm_commission_time     ON tm_teacher_commissions (created_at);

CREATE INDEX ix_tm_wallet_txn_teacher  ON tm_wallet_transactions (teacher_id, created_at);

CREATE INDEX ix_tm_wallet_txn_type     ON tm_wallet_transactions (txn_type, created_at);

CREATE INDEX ix_tm_ledger_teacher      ON tm_wallet_ledger (teacher_id, account);

CREATE INDEX ix_tm_payout_status       ON tm_payout_transactions (status, created_at);

CREATE INDEX ix_tm_notification_time   ON tm_notifications (created_at);

CREATE INDEX ix_tm_rate_window         ON tm_rate_limits (window_start);

-- -------------------------------------------------------------------------------------
-- 3. Withdrawal approvals (html_site/teacher_withdrawal_system.php)
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS teacher_payment_details (
  id BIGINT NOT NULL AUTO_INCREMENT,
  teacher_id VARCHAR(191) NOT NULL,
  upi_id VARCHAR(100) NOT NULL DEFAULT '',
  upi_mobile VARCHAR(15) NOT NULL DEFAULT '',
  qr_file VARCHAR(64) NOT NULL DEFAULT '',
  qr_mime VARCHAR(20) NOT NULL DEFAULT '',
  account_holder VARCHAR(150) NOT NULL DEFAULT '',
  account_number VARCHAR(40) NOT NULL DEFAULT '',
  ifsc VARCHAR(20) NOT NULL DEFAULT '',
  bank_name VARCHAR(100) NOT NULL DEFAULT '',
  is_current TINYINT NOT NULL DEFAULT 1,
  created_by VARCHAR(191) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY tpd_teacher (teacher_id, is_current)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS teacher_withdrawal_requests (
  id BIGINT NOT NULL AUTO_INCREMENT,
  teacher_id VARCHAR(191) NOT NULL,
  teacher_name VARCHAR(150) NOT NULL DEFAULT '',
  amount_paise BIGINT NOT NULL,
  method VARCHAR(20) NOT NULL,
  details_id BIGINT NOT NULL,
  teacher_note VARCHAR(300) NOT NULL DEFAULT '',
  status VARCHAR(20) NOT NULL,
  reserve_state VARCHAR(10) NOT NULL,
  wallet_ref VARCHAR(24) NOT NULL,
  active_key VARCHAR(191) NULL,
  admin_remark VARCHAR(500) NOT NULL DEFAULT '',
  decided_by VARCHAR(191) NOT NULL DEFAULT '',
  decided_at DATETIME NULL,
  paid_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY twr_wallet_ref (wallet_ref),
  UNIQUE KEY twr_active (active_key),
  KEY twr_teacher (teacher_id, created_at),
  KEY twr_status (status),
  CONSTRAINT twr_details_fk FOREIGN KEY (details_id) REFERENCES teacher_payment_details (id),
  CONSTRAINT twr_amount_ck CHECK (amount_paise > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS teacher_withdrawal_history (
  id BIGINT NOT NULL AUTO_INCREMENT,
  request_id BIGINT NULL,
  teacher_id VARCHAR(191) NOT NULL,
  actor VARCHAR(191) NOT NULL,
  actor_role VARCHAR(10) NOT NULL,
  action VARCHAR(30) NOT NULL,
  from_status VARCHAR(20) NOT NULL DEFAULT '',
  to_status VARCHAR(20) NOT NULL DEFAULT '',
  note VARCHAR(500) NOT NULL DEFAULT '',
  notified TINYINT NOT NULL DEFAULT 0,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY twh_request (request_id),
  KEY twh_teacher (teacher_id, created_at),
  CONSTRAINT twh_request_fk FOREIGN KEY (request_id) REFERENCES teacher_withdrawal_requests (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS teacher_payment_receipts (
  id BIGINT NOT NULL AUTO_INCREMENT,
  request_id BIGINT NOT NULL,
  teacher_id VARCHAR(191) NOT NULL,
  reference VARCHAR(60) NOT NULL,
  reference_key VARCHAR(80) NOT NULL,
  amount_paise BIGINT NOT NULL,
  method VARCHAR(20) NOT NULL,
  paid_on DATE NOT NULL,
  receipt_file VARCHAR(64) NOT NULL DEFAULT '',
  receipt_mime VARCHAR(20) NOT NULL DEFAULT '',
  admin_id VARCHAR(191) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY tpr_request (request_id),
  UNIQUE KEY tpr_reference (reference_key),
  KEY tpr_teacher (teacher_id),
  CONSTRAINT tpr_request_fk FOREIGN KEY (request_id) REFERENCES teacher_withdrawal_requests (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;

-- -------------------------------------------------------------------------------------
-- Safety triggers: the wallet ledger, wallet transactions and audit log can only be added to, never changed
-- -------------------------------------------------------------------------------------
DROP TRIGGER IF EXISTS tm_ledger_no_update;

CREATE TRIGGER tm_ledger_no_update BEFORE UPDATE ON tm_wallet_ledger FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'tm_wallet_ledger is append-only';

DROP TRIGGER IF EXISTS tm_ledger_no_delete;

CREATE TRIGGER tm_ledger_no_delete BEFORE DELETE ON tm_wallet_ledger FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'tm_wallet_ledger is append-only';

DROP TRIGGER IF EXISTS tm_wallet_txn_no_update;

CREATE TRIGGER tm_wallet_txn_no_update BEFORE UPDATE ON tm_wallet_transactions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'tm_wallet_transactions is append-only';

DROP TRIGGER IF EXISTS tm_wallet_txn_no_delete;

CREATE TRIGGER tm_wallet_txn_no_delete BEFORE DELETE ON tm_wallet_transactions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'tm_wallet_transactions is append-only';

DROP TRIGGER IF EXISTS tm_audit_no_update;

CREATE TRIGGER tm_audit_no_update BEFORE UPDATE ON tm_admin_audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'tm_admin_audit_logs is append-only';

DROP TRIGGER IF EXISTS tm_audit_no_delete;

CREATE TRIGGER tm_audit_no_delete BEFORE DELETE ON tm_admin_audit_logs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'tm_admin_audit_logs is append-only';
-- End of file (tables only).
