-- Student Cart Online: the website's database "student2_exam_portal" (html_site/site-db.php).
-- Made by db_schema('mysql'): change the tables there, then write this file again.
-- MySQL / MariaDB. In cPanel → phpMyAdmin: choose the database, then Import this file.
-- (The website makes these tables by itself the first time it connects: importing is optional.)
SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS site_meta (
  name VARCHAR(50) NOT NULL,
  value VARCHAR(255) NOT NULL,
  PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_students (
  email VARCHAR(191) NOT NULL,
  first_name VARCHAR(150) NOT NULL,
  last_name VARCHAR(150) NOT NULL,
  phone VARCHAR(40) NOT NULL,
  learner_type VARCHAR(20) NOT NULL,
  board VARCHAR(60) NOT NULL,
  class_level VARCHAR(20) NOT NULL,
  institution VARCHAR(200) NOT NULL,
  guardian_email VARCHAR(254) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  reset_hash CHAR(64) NULL,
  reset_until BIGINT NULL,
  created_at DATETIME NOT NULL,
  section VARCHAR(40) NOT NULL DEFAULT '',
  subject VARCHAR(100) NOT NULL DEFAULT '',
  chapter VARCHAR(150) NOT NULL DEFAULT '',
  id_code VARCHAR(20) NOT NULL DEFAULT '',
  PRIMARY KEY (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_exams (
  id INTEGER NOT NULL,
  title VARCHAR(200) NOT NULL,
  subject VARCHAR(100) NOT NULL,
  class_level VARCHAR(40) NOT NULL,
  chapter VARCHAR(150) NOT NULL DEFAULT '',
  description TEXT NOT NULL,
  duration_minutes INTEGER NOT NULL,
  pass_percent INTEGER NOT NULL,
  attempts_allowed INTEGER NOT NULL,
  questions_per_attempt INTEGER NOT NULL,
  shuffle_questions SMALLINT NOT NULL,
  shuffle_options SMALLINT NOT NULL,
  negative_marks DECIMAL(6,2) NOT NULL,
  show_answers SMALLINT NOT NULL,
  published SMALLINT NOT NULL,
  created_at DATETIME NOT NULL,
  lock_screen SMALLINT NOT NULL DEFAULT 1,
  lock_limit INTEGER NOT NULL DEFAULT 3,
  group_ids VARCHAR(500) NOT NULL DEFAULT '',
  board VARCHAR(60) NOT NULL DEFAULT '',
  fee_paise INTEGER NOT NULL DEFAULT -1,
  one_by_one SMALLINT NOT NULL DEFAULT 1,
  owner VARCHAR(191) NOT NULL DEFAULT '',
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_questions (
  exam_id INTEGER NOT NULL,
  id VARCHAR(20) NOT NULL,
  sort_order INTEGER NOT NULL,
  question_type VARCHAR(20) NOT NULL,
  question TEXT NOT NULL,
  options TEXT NOT NULL,
  answer VARCHAR(300) NOT NULL,
  explanation TEXT NOT NULL,
  marks INTEGER NOT NULL,
  page VARCHAR(40) NOT NULL,
  level VARCHAR(10) NOT NULL DEFAULT '',
  topic VARCHAR(100) NOT NULL DEFAULT '',
  PRIMARY KEY (exam_id, id),
  KEY site_questions_order (exam_id, sort_order),
  FOREIGN KEY (exam_id) REFERENCES site_exams (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_attempts (
  id CHAR(20) NOT NULL,
  exam_id INTEGER NOT NULL,
  exam_title VARCHAR(200) NOT NULL,
  email VARCHAR(191) NOT NULL,
  name VARCHAR(301) NOT NULL,
  status VARCHAR(10) NOT NULL,
  started BIGINT NOT NULL,
  deadline BIGINT NOT NULL,
  submitted BIGINT NULL,
  negative_marks DECIMAL(6,2) NOT NULL,
  pass_percent INTEGER NOT NULL,
  show_answers SMALLINT NOT NULL,
  questions MEDIUMTEXT NOT NULL,
  answers MEDIUMTEXT NOT NULL,
  score DECIMAL(10,2) NULL,
  total_marks INTEGER NULL,
  correct INTEGER NULL,
  wrong INTEGER NULL,
  unanswered INTEGER NULL,
  percentage DECIMAL(5,1) NULL,
  passed SMALLINT NULL,
  note VARCHAR(255) NULL,
  lock_screen SMALLINT NOT NULL DEFAULT 0,
  lock_limit INTEGER NOT NULL DEFAULT 0,
  leaves INTEGER NOT NULL DEFAULT 0,
  lock_state VARCHAR(2000) NOT NULL DEFAULT '',
  one_by_one SMALLINT NOT NULL DEFAULT 0,
  position INTEGER NOT NULL DEFAULT 0,
  try_number INTEGER NOT NULL DEFAULT 1,
  order_id VARCHAR(24) NOT NULL DEFAULT '',
  q_times TEXT NULL,
  PRIMARY KEY (id),
  KEY site_attempts_student (email, exam_id),
  KEY site_attempts_done (status, submitted)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_messages (
  id VARCHAR(24) NOT NULL,
  seq BIGINT NOT NULL,
  created_at DATETIME NOT NULL,
  name VARCHAR(100) NOT NULL,
  email VARCHAR(254) NOT NULL,
  phone VARCHAR(40) NOT NULL,
  topic VARCHAR(100) NOT NULL,
  message TEXT NOT NULL,
  answered_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY site_messages_seq (seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_registrations (
  id VARCHAR(24) NOT NULL,
  seq BIGINT NOT NULL,
  created_at DATETIME NOT NULL,
  first_name VARCHAR(150) NOT NULL,
  last_name VARCHAR(150) NOT NULL,
  email VARCHAR(191) NOT NULL,
  phone VARCHAR(40) NOT NULL,
  learner_type VARCHAR(20) NOT NULL,
  board VARCHAR(60) NOT NULL,
  class_level VARCHAR(20) NOT NULL,
  institution VARCHAR(200) NOT NULL,
  guardian_email VARCHAR(254) NOT NULL,
  PRIMARY KEY (id),
  KEY site_registrations_email (email),
  KEY site_registrations_seq (seq)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_certificates (
  code VARCHAR(20) NOT NULL,
  email VARCHAR(191) NOT NULL,
  name VARCHAR(200) NOT NULL,
  title VARCHAR(120) NOT NULL,
  line VARCHAR(400) NOT NULL,
  course VARCHAR(200) NOT NULL,
  score VARCHAR(80) NOT NULL,
  issued_on VARCHAR(10) NOT NULL,
  design VARCHAR(20) NOT NULL,
  signer VARCHAR(100) NOT NULL,
  signer_role VARCHAR(100) NOT NULL,
  attempt_id VARCHAR(20) NULL,
  exam_id INTEGER NULL,
  revoked_at DATETIME NULL,
  created_at DATETIME NOT NULL,
  class_level VARCHAR(40) NOT NULL DEFAULT '',
  subject VARCHAR(100) NOT NULL DEFAULT '',
  chapter VARCHAR(150) NOT NULL DEFAULT '',
  marks VARCHAR(40) NOT NULL DEFAULT '',
  percent VARCHAR(12) NOT NULL DEFAULT '',
  message VARCHAR(600) NOT NULL DEFAULT '',
  ai_name VARCHAR(20) NOT NULL DEFAULT '',
  owner VARCHAR(191) NOT NULL DEFAULT '',
  PRIMARY KEY (code),
  KEY site_certificates_email (email),
  KEY site_certificates_attempt (attempt_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_replies (
  id VARCHAR(24) NOT NULL,
  message_id VARCHAR(24) NOT NULL,
  created_at DATETIME NOT NULL,
  status VARCHAR(10) NOT NULL,
  source VARCHAR(10) NOT NULL,
  ai_name VARCHAR(20) NOT NULL,
  category VARCHAR(30) NOT NULL,
  need VARCHAR(300) NOT NULL,
  needs_human SMALLINT NOT NULL,
  subject VARCHAR(200) NOT NULL,
  body TEXT NOT NULL,
  error VARCHAR(300) NOT NULL,
  sent_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY site_replies_message (message_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_products (
  id VARCHAR(20) NOT NULL,
  kind VARCHAR(20) NOT NULL,
  title VARCHAR(200) NOT NULL,
  description TEXT NOT NULL,
  class_level VARCHAR(40) NOT NULL DEFAULT '',
  subject VARCHAR(100) NOT NULL DEFAULT '',
  price_paise INTEGER NOT NULL,
  file_name VARCHAR(200) NOT NULL,
  file_path VARCHAR(255) NOT NULL,
  file_size BIGINT NOT NULL,
  pages VARCHAR(20) NOT NULL DEFAULT '',
  published SMALLINT NOT NULL,
  cover VARCHAR(64) NOT NULL DEFAULT '',
  duration_minutes INTEGER NOT NULL DEFAULT 0,
  sort_order INTEGER NOT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_orders (
  id VARCHAR(24) NOT NULL,
  product_id VARCHAR(20) NOT NULL,
  product_title VARCHAR(200) NOT NULL,
  email VARCHAR(191) NOT NULL,
  name VARCHAR(200) NOT NULL,
  amount_paise INTEGER NOT NULL,
  status VARCHAR(20) NOT NULL,
  utr VARCHAR(40) NOT NULL,
  paid_from VARCHAR(100) NOT NULL DEFAULT '',
  screenshot VARCHAR(80) NOT NULL,
  submitted_at DATETIME NULL,
  ai_verdict VARCHAR(20) NOT NULL,
  ai_notes VARCHAR(1000) NOT NULL,
  ai_name VARCHAR(20) NOT NULL,
  admin_note VARCHAR(500) NOT NULL,
  decided_at DATETIME NULL,
  downloads INTEGER NOT NULL,
  created_at DATETIME NOT NULL,
  admin_mail VARCHAR(10) NOT NULL DEFAULT '',
  shot_hash VARCHAR(64) NOT NULL DEFAULT '',
  decided_by VARCHAR(10) NOT NULL DEFAULT '',
  ai_checks VARCHAR(2000) NOT NULL DEFAULT '',
  pay_method VARCHAR(10) NOT NULL DEFAULT '',
  gw_link VARCHAR(40) NOT NULL DEFAULT '',
  gw_url VARCHAR(255) NOT NULL DEFAULT '',
  gw_until BIGINT NOT NULL DEFAULT 0,
  gw_payment VARCHAR(40) NOT NULL DEFAULT '',
  refunded_paise INTEGER NOT NULL DEFAULT 0,
  reminded SMALLINT NOT NULL DEFAULT 0,
  gw_via VARCHAR(12) NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  KEY site_orders_email (email),
  KEY site_orders_utr (utr),
  KEY site_orders_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_wallets (
  email VARCHAR(191) NOT NULL,
  balance_paise BIGINT NOT NULL,
  updated_at DATETIME NOT NULL,
  PRIMARY KEY (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_wallet_tx (
  id VARCHAR(40) NOT NULL,
  email VARCHAR(191) NOT NULL,
  amount_paise BIGINT NOT NULL,
  balance_paise BIGINT NOT NULL,
  kind VARCHAR(12) NOT NULL,
  ref VARCHAR(40) NOT NULL,
  note VARCHAR(300) NOT NULL,
  created_by VARCHAR(191) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY site_wallet_tx_email (email, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_refunds (
  id CHAR(20) NOT NULL,
  order_id VARCHAR(24) NOT NULL,
  email VARCHAR(191) NOT NULL,
  amount_paise INTEGER NOT NULL,
  reason VARCHAR(20) NOT NULL,
  message VARCHAR(1000) NOT NULL,
  status VARCHAR(12) NOT NULL,
  refund_to VARCHAR(10) NOT NULL DEFAULT '',
  gw_via VARCHAR(12) NOT NULL DEFAULT '',
  gw_refund VARCHAR(64) NOT NULL DEFAULT '',
  gw_state VARCHAR(12) NOT NULL DEFAULT '',
  note VARCHAR(500) NOT NULL DEFAULT '',
  auto SMALLINT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  decided_at DATETIME NULL,
  decided_by VARCHAR(191) NOT NULL DEFAULT '',
  checked_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY site_refunds_order (order_id),
  KEY site_refunds_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_slides (
  id CHAR(20) NOT NULL,
  kind VARCHAR(10) NOT NULL,
  category VARCHAR(12) NOT NULL,
  title VARCHAR(200) NOT NULL,
  body VARCHAR(1000) NOT NULL,
  link VARCHAR(300) NOT NULL,
  button VARCHAR(60) NOT NULL,
  icon VARCHAR(16) NOT NULL,
  image VARCHAR(64) NOT NULL,
  sort_order INTEGER NOT NULL,
  published SMALLINT NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  KEY site_slides_kind (kind)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_chats (
  id CHAR(24) NOT NULL,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  page VARCHAR(200) NOT NULL,
  turns MEDIUMTEXT NOT NULL,
  asked INTEGER NOT NULL,
  name VARCHAR(100) NOT NULL,
  email VARCHAR(254) NOT NULL,
  phone VARCHAR(40) NOT NULL,
  message_id VARCHAR(24) NOT NULL DEFAULT '',
  ai_name VARCHAR(20) NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  KEY site_chats_time (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_auto_log (
  id CHAR(20) NOT NULL,
  created_at DATETIME NOT NULL,
  job VARCHAR(20) NOT NULL,
  status VARCHAR(10) NOT NULL,
  title VARCHAR(255) NOT NULL,
  detail TEXT NOT NULL,
  ai_name VARCHAR(20) NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  KEY site_auto_log_time (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_feedback (
  attempt_id CHAR(20) NOT NULL,
  email VARCHAR(191) NOT NULL,
  body TEXT NOT NULL,
  ai_name VARCHAR(20) NOT NULL,
  emailed SMALLINT NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (attempt_id),
  KEY site_feedback_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_signins (
  id CHAR(20) NOT NULL,
  created_at DATETIME NOT NULL,
  who VARCHAR(191) NOT NULL,
  event VARCHAR(20) NOT NULL,
  ok SMALLINT NOT NULL,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  agent VARCHAR(255) NOT NULL DEFAULT '',
  detail VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  KEY site_signins_who (who, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_trusted (
  id CHAR(20) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  who VARCHAR(191) NOT NULL,
  pw_tag VARCHAR(64) NOT NULL,
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  last_used DATETIME NOT NULL,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  agent VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (id),
  KEY site_trusted_who (who)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_payment_claims (
  claim VARCHAR(100) NOT NULL,
  order_id VARCHAR(24) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (claim)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_school_items (
  kind VARCHAR(10) NOT NULL,
  name VARCHAR(100) NOT NULL,
  sort_order INTEGER NOT NULL,
  PRIMARY KEY (kind, name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_groups (
  id INTEGER NOT NULL,
  name VARCHAR(100) NOT NULL,
  note VARCHAR(255) NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_group_members (
  group_id INTEGER NOT NULL,
  email VARCHAR(191) NOT NULL,
  PRIMARY KEY (group_id, email),
  KEY site_group_members_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_staff (
  email VARCHAR(191) NOT NULL,
  name VARCHAR(150) NOT NULL,
  phone VARCHAR(40) NOT NULL,
  subject VARCHAR(100) NOT NULL,
  role VARCHAR(20) NOT NULL,
  permissions VARCHAR(500) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  active SMALLINT NOT NULL,
  created_at DATETIME NOT NULL,
  last_login DATETIME NULL,
  reset_hash CHAR(64) NULL,
  reset_until BIGINT NULL,
  vault_hash VARCHAR(255) NOT NULL DEFAULT '',
  payout_upi VARCHAR(100) NOT NULL DEFAULT '',
  payout_name VARCHAR(150) NOT NULL DEFAULT '',
  payout_account VARCHAR(40) NOT NULL DEFAULT '',
  payout_ifsc VARCHAR(20) NOT NULL DEFAULT '',
  payout_bank VARCHAR(100) NOT NULL DEFAULT '',
  PRIMARY KEY (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_parents (
  email VARCHAR(191) NOT NULL,
  name VARCHAR(150) NOT NULL,
  phone VARCHAR(40) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  active SMALLINT NOT NULL,
  created_at DATETIME NOT NULL,
  last_login DATETIME NULL,
  reset_hash CHAR(64) NULL,
  reset_until BIGINT NULL,
  PRIMARY KEY (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_library (
  id CHAR(20) NOT NULL,
  kind VARCHAR(10) NOT NULL,
  title VARCHAR(200) NOT NULL,
  subject VARCHAR(100) NOT NULL,
  class_level VARCHAR(20) NOT NULL,
  description TEXT NOT NULL,
  file_name VARCHAR(200) NOT NULL,
  file_path VARCHAR(100) NOT NULL,
  file_size BIGINT NOT NULL,
  uploaded_by VARCHAR(191) NOT NULL,
  downloads INTEGER NOT NULL,
  published SMALLINT NOT NULL,
  created_at DATETIME NOT NULL,
  owner VARCHAR(191) NOT NULL DEFAULT '',
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_notices (
  id CHAR(20) NOT NULL,
  kind VARCHAR(10) NOT NULL,
  title VARCHAR(200) NOT NULL,
  body TEXT NOT NULL,
  event_date VARCHAR(10) NOT NULL,
  event_time VARCHAR(10) NOT NULL,
  place VARCHAR(200) NOT NULL,
  audience VARCHAR(10) NOT NULL,
  pinned SMALLINT NOT NULL,
  author VARCHAR(150) NOT NULL,
  created_at DATETIME NOT NULL,
  owner VARCHAR(191) NOT NULL DEFAULT '',
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_inbox (
  id CHAR(20) NOT NULL,
  created_at DATETIME NOT NULL,
  sender VARCHAR(150) NOT NULL,
  to_kind VARCHAR(10) NOT NULL,
  to_value VARCHAR(191) NOT NULL,
  subject VARCHAR(200) NOT NULL,
  body TEXT NOT NULL,
  emailed INTEGER NOT NULL,
  owner VARCHAR(191) NOT NULL DEFAULT '',
  PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_inbox_read (
  message_id CHAR(20) NOT NULL,
  email VARCHAR(191) NOT NULL,
  read_at DATETIME NOT NULL,
  PRIMARY KEY (message_id, email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_exam_share (
  exam_id INTEGER NOT NULL,
  locked SMALLINT NOT NULL DEFAULT 0,
  code_hash VARCHAR(255) NOT NULL DEFAULT '',
  updated_at DATETIME NOT NULL,
  updated_by VARCHAR(191) NOT NULL DEFAULT '',
  PRIMARY KEY (exam_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_exam_access (
  exam_id INTEGER NOT NULL,
  email VARCHAR(191) NOT NULL,
  status VARCHAR(10) NOT NULL,
  how VARCHAR(10) NOT NULL,
  note VARCHAR(300) NOT NULL DEFAULT '',
  asked_at DATETIME NOT NULL,
  decided_at DATETIME NULL,
  decided_by VARCHAR(191) NOT NULL DEFAULT '',
  PRIMARY KEY (exam_id, email),
  KEY site_exam_access_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_earnings (
  order_id VARCHAR(24) NOT NULL,
  kind VARCHAR(6) NOT NULL,
  email VARCHAR(191) NOT NULL,
  exam_id INTEGER NOT NULL,
  student VARCHAR(191) NOT NULL,
  student_name VARCHAR(200) NOT NULL DEFAULT '',
  paid_paise INTEGER NOT NULL,
  percent INTEGER NOT NULL,
  share_paise INTEGER NOT NULL,
  earned_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (order_id, kind),
  KEY site_earnings_email (email, earned_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS site_payouts (
  id VARCHAR(24) NOT NULL,
  email VARCHAR(191) NOT NULL,
  amount_paise BIGINT NOT NULL,
  method VARCHAR(10) NOT NULL,
  upi VARCHAR(100) NOT NULL DEFAULT '',
  account_name VARCHAR(150) NOT NULL DEFAULT '',
  account_number VARCHAR(40) NOT NULL DEFAULT '',
  ifsc VARCHAR(20) NOT NULL DEFAULT '',
  bank VARCHAR(100) NOT NULL DEFAULT '',
  status VARCHAR(10) NOT NULL,
  note VARCHAR(300) NOT NULL DEFAULT '',
  admin_note VARCHAR(300) NOT NULL DEFAULT '',
  reference VARCHAR(60) NOT NULL DEFAULT '',
  requested_at DATETIME NOT NULL,
  decided_at DATETIME NULL,
  decided_by VARCHAR(191) NOT NULL DEFAULT '',
  paid_at DATETIME NULL,
  PRIMARY KEY (id),
  KEY site_payouts_email (email),
  KEY site_payouts_status (status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
