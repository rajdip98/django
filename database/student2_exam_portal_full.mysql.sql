-- =====================================================================================
-- Student Cart Online (studentcartonline.in) – the website's database "student2_exam_portal"
-- MySQL / MariaDB, schema version 21, no data yet.
-- =====================================================================================
-- Made by html_site/db-export.php from html_site/site-db.php; write it again after changing the tables.
--
-- HOW TO USE IT ON CPANEL
--  1. cPanel → MySQL® Databases → Create New Database: student2_exam_portal
--     (cPanel adds your account name in front, e.g. youruser_student2_exam_portal).
--  2. Same page → Add New User: a user name and a strong password (write them down).
--     Then "Add User To Database": choose that user and database → ALL PRIVILEGES → Make Changes.
--  3. cPanel → phpMyAdmin → click the database on the left → Import → choose this file → Import.
--  4. Website admin (https://studentcartonline.in/admin.html) → Settings → Database:
--       Database: MySQL / MariaDB   Server: localhost   Port: 3306 (or empty)
--       Database name: youruser_student2_exam_portal   User: youruser_…   Password: the user's password
--     → Connect. The website copies its data (students, exams, results, orders…) into it.
--  (Importing is optional: the website also makes these tables by itself when it connects.)
--
-- TABLES
--   site_meta            The database's own notes: its version (schema), when it was made, the next exam number.
--   site_students        Student accounts (register.php). Students log in with their email and password.
--   site_exams           Exams written in Admin → Exams.
--   site_questions       The questions of each exam.
--   site_attempts        Every exam a student started or finished, with the questions they got and their answers.
--   site_messages        Messages sent with the contact page form.
--   site_registrations   Every registration form sent (a copy, kept even if the account is removed).
--   site_certificates    Certificates (Admin → Certificates). Anyone can check one at certificate.php with its code.
--   site_replies         Replies to contact messages: the AI's drafts and the emails sent.
--   site_products        Shop items: e-books, notes, question banks and video courses (Admin → Shop, Admin → Video courses).
--   site_orders          Shop orders and exam fees. The download or exam opens only when the payment is approved (by the admin, by the AI when every check passed, from the wallet, or online when Razorpay or PhonePe confirms it).
--   site_wallets         The wallet (Admin → Wallet): what each student has in it.
--   site_wallet_tx       Every change to a wallet: money added, spent, given back or changed by the admin.
--   site_refunds         Money given back for an order (Shop → Refunds & returns), asked for by the student or done by the admin or by itself.
--   site_slides          The home page's sliders (Admin → Settings → Home page sliders).
--   site_chats           The "Ask us" chat on the website (chat.php; Admin → AI Assistant → Website chat).
--   site_auto_log        What the AI automation did by itself (Admin → AI Automation → Activity).
--   site_feedback        The AI's feedback for a student on a finished exam (shown with the result).
--   site_signins         The admin's sign-in history: passwords, emailed codes, trusted browsers and security changes (Settings → Security).
--   site_trusted         Browsers an admin trusted for 30 days after typing the emailed code.
--   site_payment_claims  UTRs and screenshots that paid for an order: each can pay for one order only.
--   site_school_items    The lists in Admin → School: classes, sections and subjects.
--   site_groups          Student groups (Admin → School → Groups); an exam can be given to some groups only.
--   site_group_members   Who is in each group.
--   site_staff           System admins, teachers and office staff who sign in to the admin with their email, and the parts each may use.
--   site_parents         Parents who sign in to the parent portal (parent.php); their children give this email as the parent's.
--   site_library         The study library (library.php): PDFs of books, notes and question banks the teachers upload.
--   site_notices         The notice board (notices.php): notices, events, holidays and exam dates.
--   site_inbox           Messages from the teachers to students (My account → Messages, and by email).
--   site_inbox_read      Which student has opened which message.
--   site_exam_share      Exam sharing (Exam Vault): each exam's share code and the admin's lock.
--   site_exam_access     Which teacher asked for, or may read, another person's exam (Exam Vault → Shared exams).
--   site_earnings        Teacher earnings: the teacher's share of each paid exam fee (and the share taken back when a fee is given back).
--   site_payouts         Payouts the teachers ask for from their earnings (Admin → Teacher earnings).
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

SET FOREIGN_KEY_CHECKS = 1;
-- End of file (tables only).
