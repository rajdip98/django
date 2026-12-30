-- =====================================================================================
-- Student Cart Online (studentcartonline.in): the COMPLETE database, PostgreSQL
-- Every table of the website, no data yet:
--   1. the website (students, exams, results, shop, wallet, teachers, earnings…): 60 statements
--   2. Teacher Enterprise (teachers' question vaults, exams, wallets, withdrawals, audit log): 23 tables, all starting with tm_
--   3. Withdrawal approvals (teacher_withdrawal_system.php: teachers ask, the admin approves and pays by UPI,
--      PhonePe, Google Pay or bank): 4 tables
-- =====================================================================================
-- Made by deploy/make_complete_sql.php from the website's own code: write it again after changing the tables.
-- Importing is optional: the website, Teacher Enterprise and the withdrawal page also make their tables by
-- themselves the first time. Import it into a NEW, EMPTY database.
--
-- HOW TO USE IT
--  1. Make a new database, for example studentcart, and a user who owns it (pgAdmin, your hosting's panel,
--     or: createdb -O youruser studentcart).
--  2. psql -h localhost -U youruser -d studentcart -f studentcartonline_complete.pgsql.sql
--     (or pgAdmin → the database → Query Tool → open this file → Execute).
--  3. Website admin (https://studentcartonline.in/admin.html) → Settings → Database:
--       Database: PostgreSQL   Server: your PostgreSQL server   Port: 5432 (or empty)
--       Database name: studentcart   User and password: the database user's
--     → Connect. The website copies its data (students, exams, results, orders, Teacher Enterprise…) into it.
-- =====================================================================================

SET client_encoding = 'UTF8';
SET client_min_messages = warning;   -- no "does not exist, skipping" notes on a new database

-- -------------------------------------------------------------------------------------
-- 1. The website (html_site/site-db.php)
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS site_meta (
  name VARCHAR(50) NOT NULL,
  value VARCHAR(255) NOT NULL,
  PRIMARY KEY (name)
);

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
  created_at TIMESTAMP(0) NOT NULL,
  section VARCHAR(40) NOT NULL DEFAULT '',
  subject VARCHAR(100) NOT NULL DEFAULT '',
  chapter VARCHAR(150) NOT NULL DEFAULT '',
  id_code VARCHAR(20) NOT NULL DEFAULT '',
  PRIMARY KEY (email)
);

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
  created_at TIMESTAMP(0) NOT NULL,
  lock_screen SMALLINT NOT NULL DEFAULT 1,
  lock_limit INTEGER NOT NULL DEFAULT 3,
  group_ids VARCHAR(500) NOT NULL DEFAULT '',
  board VARCHAR(60) NOT NULL DEFAULT '',
  fee_paise INTEGER NOT NULL DEFAULT -1,
  one_by_one SMALLINT NOT NULL DEFAULT 1,
  owner VARCHAR(191) NOT NULL DEFAULT '',
  PRIMARY KEY (id)
);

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
  FOREIGN KEY (exam_id) REFERENCES site_exams (id) ON DELETE CASCADE
);

CREATE INDEX IF NOT EXISTS site_questions_order ON site_questions (exam_id, sort_order);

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
  questions TEXT NOT NULL,
  answers TEXT NOT NULL,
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
  PRIMARY KEY (id)
);

CREATE INDEX IF NOT EXISTS site_attempts_student ON site_attempts (email, exam_id);

CREATE INDEX IF NOT EXISTS site_attempts_done ON site_attempts (status, submitted);

CREATE TABLE IF NOT EXISTS site_messages (
  id VARCHAR(24) NOT NULL,
  seq BIGINT NOT NULL,
  created_at TIMESTAMP(0) NOT NULL,
  name VARCHAR(100) NOT NULL,
  email VARCHAR(254) NOT NULL,
  phone VARCHAR(40) NOT NULL,
  topic VARCHAR(100) NOT NULL,
  message TEXT NOT NULL,
  answered_at TIMESTAMP(0) NULL,
  PRIMARY KEY (id)
);

CREATE INDEX IF NOT EXISTS site_messages_seq ON site_messages (seq);

CREATE TABLE IF NOT EXISTS site_registrations (
  id VARCHAR(24) NOT NULL,
  seq BIGINT NOT NULL,
  created_at TIMESTAMP(0) NOT NULL,
  first_name VARCHAR(150) NOT NULL,
  last_name VARCHAR(150) NOT NULL,
  email VARCHAR(191) NOT NULL,
  phone VARCHAR(40) NOT NULL,
  learner_type VARCHAR(20) NOT NULL,
  board VARCHAR(60) NOT NULL,
  class_level VARCHAR(20) NOT NULL,
  institution VARCHAR(200) NOT NULL,
  guardian_email VARCHAR(254) NOT NULL,
  PRIMARY KEY (id)
);

CREATE INDEX IF NOT EXISTS site_registrations_email ON site_registrations (email);

CREATE INDEX IF NOT EXISTS site_registrations_seq ON site_registrations (seq);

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
  revoked_at TIMESTAMP(0) NULL,
  created_at TIMESTAMP(0) NOT NULL,
  class_level VARCHAR(40) NOT NULL DEFAULT '',
  subject VARCHAR(100) NOT NULL DEFAULT '',
  chapter VARCHAR(150) NOT NULL DEFAULT '',
  marks VARCHAR(40) NOT NULL DEFAULT '',
  percent VARCHAR(12) NOT NULL DEFAULT '',
  message VARCHAR(600) NOT NULL DEFAULT '',
  ai_name VARCHAR(20) NOT NULL DEFAULT '',
  owner VARCHAR(191) NOT NULL DEFAULT '',
  PRIMARY KEY (code)
);

CREATE INDEX IF NOT EXISTS site_certificates_email ON site_certificates (email);

CREATE INDEX IF NOT EXISTS site_certificates_attempt ON site_certificates (attempt_id);

CREATE TABLE IF NOT EXISTS site_replies (
  id VARCHAR(24) NOT NULL,
  message_id VARCHAR(24) NOT NULL,
  created_at TIMESTAMP(0) NOT NULL,
  status VARCHAR(10) NOT NULL,
  source VARCHAR(10) NOT NULL,
  ai_name VARCHAR(20) NOT NULL,
  category VARCHAR(30) NOT NULL,
  need VARCHAR(300) NOT NULL,
  needs_human SMALLINT NOT NULL,
  subject VARCHAR(200) NOT NULL,
  body TEXT NOT NULL,
  error VARCHAR(300) NOT NULL,
  sent_at TIMESTAMP(0) NULL,
  PRIMARY KEY (id)
);

CREATE INDEX IF NOT EXISTS site_replies_message ON site_replies (message_id);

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
  created_at TIMESTAMP(0) NOT NULL,
  updated_at TIMESTAMP(0) NOT NULL,
  PRIMARY KEY (id)
);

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
  submitted_at TIMESTAMP(0) NULL,
  ai_verdict VARCHAR(20) NOT NULL,
  ai_notes VARCHAR(1000) NOT NULL,
  ai_name VARCHAR(20) NOT NULL,
  admin_note VARCHAR(500) NOT NULL,
  decided_at TIMESTAMP(0) NULL,
  downloads INTEGER NOT NULL,
  created_at TIMESTAMP(0) NOT NULL,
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
  PRIMARY KEY (id)
);

CREATE INDEX IF NOT EXISTS site_orders_email ON site_orders (email);

CREATE INDEX IF NOT EXISTS site_orders_utr ON site_orders (utr);

CREATE INDEX IF NOT EXISTS site_orders_status ON site_orders (status);

CREATE TABLE IF NOT EXISTS site_wallets (
  email VARCHAR(191) NOT NULL,
  balance_paise BIGINT NOT NULL,
  updated_at TIMESTAMP(0) NOT NULL,
  PRIMARY KEY (email)
);

CREATE TABLE IF NOT EXISTS site_wallet_tx (
  id VARCHAR(40) NOT NULL,
  email VARCHAR(191) NOT NULL,
  amount_paise BIGINT NOT NULL,
  balance_paise BIGINT NOT NULL,
  kind VARCHAR(12) NOT NULL,
  ref VARCHAR(40) NOT NULL,
  note VARCHAR(300) NOT NULL,
  created_by VARCHAR(191) NOT NULL,
  created_at TIMESTAMP(0) NOT NULL,
  PRIMARY KEY (id)
);

CREATE INDEX IF NOT EXISTS site_wallet_tx_email ON site_wallet_tx (email, created_at);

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
  created_at TIMESTAMP(0) NOT NULL,
  decided_at TIMESTAMP(0) NULL,
  decided_by VARCHAR(191) NOT NULL DEFAULT '',
  checked_at TIMESTAMP(0) NULL,
  PRIMARY KEY (id)
);

CREATE INDEX IF NOT EXISTS site_refunds_order ON site_refunds (order_id);

CREATE INDEX IF NOT EXISTS site_refunds_status ON site_refunds (status);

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
  created_at TIMESTAMP(0) NOT NULL,
  PRIMARY KEY (id)
);

CREATE INDEX IF NOT EXISTS site_slides_kind ON site_slides (kind);

CREATE TABLE IF NOT EXISTS site_chats (
  id CHAR(24) NOT NULL,
  created_at TIMESTAMP(0) NOT NULL,
  updated_at TIMESTAMP(0) NOT NULL,
  page VARCHAR(200) NOT NULL,
  turns TEXT NOT NULL,
  asked INTEGER NOT NULL,
  name VARCHAR(100) NOT NULL,
  email VARCHAR(254) NOT NULL,
  phone VARCHAR(40) NOT NULL,
  message_id VARCHAR(24) NOT NULL DEFAULT '',
  ai_name VARCHAR(20) NOT NULL DEFAULT '',
  PRIMARY KEY (id)
);

CREATE INDEX IF NOT EXISTS site_chats_time ON site_chats (updated_at);

CREATE TABLE IF NOT EXISTS site_auto_log (
  id CHAR(20) NOT NULL,
  created_at TIMESTAMP(0) NOT NULL,
  job VARCHAR(20) NOT NULL,
  status VARCHAR(10) NOT NULL,
  title VARCHAR(255) NOT NULL,
  detail TEXT NOT NULL,
  ai_name VARCHAR(20) NOT NULL DEFAULT '',
  PRIMARY KEY (id)
);

CREATE INDEX IF NOT EXISTS site_auto_log_time ON site_auto_log (created_at);

CREATE TABLE IF NOT EXISTS site_feedback (
  attempt_id CHAR(20) NOT NULL,
  email VARCHAR(191) NOT NULL,
  body TEXT NOT NULL,
  ai_name VARCHAR(20) NOT NULL,
  emailed SMALLINT NOT NULL,
  created_at TIMESTAMP(0) NOT NULL,
  PRIMARY KEY (attempt_id)
);

CREATE INDEX IF NOT EXISTS site_feedback_email ON site_feedback (email);

CREATE TABLE IF NOT EXISTS site_signins (
  id CHAR(20) NOT NULL,
  created_at TIMESTAMP(0) NOT NULL,
  who VARCHAR(191) NOT NULL,
  event VARCHAR(20) NOT NULL,
  ok SMALLINT NOT NULL,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  agent VARCHAR(255) NOT NULL DEFAULT '',
  detail VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (id)
);

CREATE INDEX IF NOT EXISTS site_signins_who ON site_signins (who, created_at);

CREATE TABLE IF NOT EXISTS site_trusted (
  id CHAR(20) NOT NULL,
  token_hash CHAR(64) NOT NULL,
  who VARCHAR(191) NOT NULL,
  pw_tag VARCHAR(64) NOT NULL,
  created_at TIMESTAMP(0) NOT NULL,
  expires_at TIMESTAMP(0) NOT NULL,
  last_used TIMESTAMP(0) NOT NULL,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  agent VARCHAR(255) NOT NULL DEFAULT '',
  PRIMARY KEY (id)
);

CREATE INDEX IF NOT EXISTS site_trusted_who ON site_trusted (who);

CREATE TABLE IF NOT EXISTS site_payment_claims (
  claim VARCHAR(100) NOT NULL,
  order_id VARCHAR(24) NOT NULL,
  created_at TIMESTAMP(0) NOT NULL,
  PRIMARY KEY (claim)
);

CREATE TABLE IF NOT EXISTS site_school_items (
  kind VARCHAR(10) NOT NULL,
  name VARCHAR(100) NOT NULL,
  sort_order INTEGER NOT NULL,
  PRIMARY KEY (kind, name)
);

CREATE TABLE IF NOT EXISTS site_groups (
  id INTEGER NOT NULL,
  name VARCHAR(100) NOT NULL,
  note VARCHAR(255) NOT NULL,
  created_at TIMESTAMP(0) NOT NULL,
  PRIMARY KEY (id)
);

CREATE TABLE IF NOT EXISTS site_group_members (
  group_id INTEGER NOT NULL,
  email VARCHAR(191) NOT NULL,
  PRIMARY KEY (group_id, email)
);

CREATE INDEX IF NOT EXISTS site_group_members_email ON site_group_members (email);

CREATE TABLE IF NOT EXISTS site_staff (
  email VARCHAR(191) NOT NULL,
  name VARCHAR(150) NOT NULL,
  phone VARCHAR(40) NOT NULL,
  subject VARCHAR(100) NOT NULL,
  role VARCHAR(20) NOT NULL,
  permissions VARCHAR(500) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  active SMALLINT NOT NULL,
  created_at TIMESTAMP(0) NOT NULL,
  last_login TIMESTAMP(0) NULL,
  reset_hash CHAR(64) NULL,
  reset_until BIGINT NULL,
  vault_hash VARCHAR(255) NOT NULL DEFAULT '',
  payout_upi VARCHAR(100) NOT NULL DEFAULT '',
  payout_name VARCHAR(150) NOT NULL DEFAULT '',
  payout_account VARCHAR(40) NOT NULL DEFAULT '',
  payout_ifsc VARCHAR(20) NOT NULL DEFAULT '',
  payout_bank VARCHAR(100) NOT NULL DEFAULT '',
  PRIMARY KEY (email)
);

CREATE TABLE IF NOT EXISTS site_parents (
  email VARCHAR(191) NOT NULL,
  name VARCHAR(150) NOT NULL,
  phone VARCHAR(40) NOT NULL,
  password_hash VARCHAR(255) NOT NULL,
  active SMALLINT NOT NULL,
  created_at TIMESTAMP(0) NOT NULL,
  last_login TIMESTAMP(0) NULL,
  reset_hash CHAR(64) NULL,
  reset_until BIGINT NULL,
  PRIMARY KEY (email)
);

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
  created_at TIMESTAMP(0) NOT NULL,
  owner VARCHAR(191) NOT NULL DEFAULT '',
  PRIMARY KEY (id)
);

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
  created_at TIMESTAMP(0) NOT NULL,
  owner VARCHAR(191) NOT NULL DEFAULT '',
  PRIMARY KEY (id)
);

CREATE TABLE IF NOT EXISTS site_inbox (
  id CHAR(20) NOT NULL,
  created_at TIMESTAMP(0) NOT NULL,
  sender VARCHAR(150) NOT NULL,
  to_kind VARCHAR(10) NOT NULL,
  to_value VARCHAR(191) NOT NULL,
  subject VARCHAR(200) NOT NULL,
  body TEXT NOT NULL,
  emailed INTEGER NOT NULL,
  owner VARCHAR(191) NOT NULL DEFAULT '',
  PRIMARY KEY (id)
);

CREATE TABLE IF NOT EXISTS site_inbox_read (
  message_id CHAR(20) NOT NULL,
  email VARCHAR(191) NOT NULL,
  read_at TIMESTAMP(0) NOT NULL,
  PRIMARY KEY (message_id, email)
);

CREATE TABLE IF NOT EXISTS site_exam_share (
  exam_id INTEGER NOT NULL,
  locked SMALLINT NOT NULL DEFAULT 0,
  code_hash VARCHAR(255) NOT NULL DEFAULT '',
  updated_at TIMESTAMP(0) NOT NULL,
  updated_by VARCHAR(191) NOT NULL DEFAULT '',
  PRIMARY KEY (exam_id)
);

CREATE TABLE IF NOT EXISTS site_exam_access (
  exam_id INTEGER NOT NULL,
  email VARCHAR(191) NOT NULL,
  status VARCHAR(10) NOT NULL,
  how VARCHAR(10) NOT NULL,
  note VARCHAR(300) NOT NULL DEFAULT '',
  asked_at TIMESTAMP(0) NOT NULL,
  decided_at TIMESTAMP(0) NULL,
  decided_by VARCHAR(191) NOT NULL DEFAULT '',
  PRIMARY KEY (exam_id, email)
);

CREATE INDEX IF NOT EXISTS site_exam_access_email ON site_exam_access (email);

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
  earned_at TIMESTAMP(0) NOT NULL,
  created_at TIMESTAMP(0) NOT NULL,
  PRIMARY KEY (order_id, kind)
);

CREATE INDEX IF NOT EXISTS site_earnings_email ON site_earnings (email, earned_at);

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
  requested_at TIMESTAMP(0) NOT NULL,
  decided_at TIMESTAMP(0) NULL,
  decided_by VARCHAR(191) NOT NULL DEFAULT '',
  paid_at TIMESTAMP(0) NULL,
  PRIMARY KEY (id)
);

CREATE INDEX IF NOT EXISTS site_payouts_email ON site_payouts (email);

CREATE INDEX IF NOT EXISTS site_payouts_status ON site_payouts (status);

INSERT INTO site_meta (name, value) VALUES ('schema', '21') ON CONFLICT DO NOTHING;

-- -------------------------------------------------------------------------------------
-- 2. Teacher Enterprise (teacher_enterprise_module/includes/installer.php): tables starting with tm_
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS tm_teacher_profiles (
  id BIGSERIAL NOT NULL,
  external_user_id VARCHAR(191) NULL,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(191) NOT NULL,
  phone VARCHAR(20) NULL,
  subject VARCHAR(120) NULL,
  password_hash VARCHAR(255) NULL,
  status VARCHAR(9) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','active','suspended')),
  approved_by VARCHAR(191) NULL,
  approved_at TIMESTAMP(0) NULL,
  last_login_at TIMESTAMP(0) NULL,
  created_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id),
  CONSTRAINT uq_tm_teacher_email UNIQUE (email),
  CONSTRAINT uq_tm_teacher_external UNIQUE (external_user_id)
);

CREATE TABLE IF NOT EXISTS tm_students (
  id BIGSERIAL NOT NULL,
  external_user_id VARCHAR(191) NULL,
  name VARCHAR(120) NOT NULL,
  email VARCHAR(191) NOT NULL,
  password_hash VARCHAR(255) NULL,
  status VARCHAR(7) NOT NULL DEFAULT 'active' CHECK (status IN ('active','blocked')),
  registered_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id),
  CONSTRAINT uq_tm_student_email UNIQUE (email),
  CONSTRAINT uq_tm_student_external UNIQUE (external_user_id)
);

CREATE TABLE IF NOT EXISTS tm_question_banks (
  id BIGSERIAL NOT NULL,
  teacher_id BIGINT NOT NULL CHECK (teacher_id >= 0),
  title VARCHAR(160) NOT NULL,
  subject VARCHAR(120) NULL,
  class_level VARCHAR(40) NULL,
  description TEXT NULL,
  status VARCHAR(8) NOT NULL DEFAULT 'active' CHECK (status IN ('active','archived')),
  created_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id),
  CONSTRAINT fk_tm_bank_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS tm_questions (
  id BIGSERIAL NOT NULL,
  bank_id BIGINT NOT NULL CHECK (bank_id >= 0),
  teacher_id BIGINT NOT NULL CHECK (teacher_id >= 0),
  qtype VARCHAR(12) NOT NULL DEFAULT 'mcq' CHECK (qtype IN ('mcq','true_false','short_answer')),
  question_text TEXT NOT NULL,
  options_json TEXT NULL,
  correct_answer VARCHAR(500) NOT NULL,
  explanation TEXT NULL,
  marks NUMERIC(6,2) NOT NULL DEFAULT 1.00,
  difficulty VARCHAR(6) NOT NULL DEFAULT 'medium' CHECK (difficulty IN ('easy','medium','hard')),
  status VARCHAR(8) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected')),
  review_note VARCHAR(500) NULL,
  reviewed_by VARCHAR(191) NULL,
  reviewed_at TIMESTAMP(0) NULL,
  content_hash CHAR(64) NOT NULL,
  deleted_at TIMESTAMP(0) NULL,
  created_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id),
  CONSTRAINT uq_tm_question_hash UNIQUE (bank_id, content_hash),
  CONSTRAINT fk_tm_question_bank FOREIGN KEY (bank_id) REFERENCES tm_question_banks (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_question_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT ck_tm_question_marks CHECK (marks > 0 AND marks <= 100)
);

CREATE TABLE IF NOT EXISTS tm_access_requests (
  id BIGSERIAL NOT NULL,
  bank_id BIGINT NOT NULL CHECK (bank_id >= 0),
  requester_teacher_id BIGINT NOT NULL CHECK (requester_teacher_id >= 0),
  owner_teacher_id BIGINT NOT NULL CHECK (owner_teacher_id >= 0),
  want_view SMALLINT NOT NULL DEFAULT 1,
  want_use SMALLINT NOT NULL DEFAULT 0,
  want_edit SMALLINT NOT NULL DEFAULT 0,
  want_download SMALLINT NOT NULL DEFAULT 0,
  duration_days BIGINT NULL CHECK (duration_days >= 0),
  message VARCHAR(500) NULL,
  status VARCHAR(9) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','rejected','cancelled')),
  pending_guard SMALLINT NULL DEFAULT 1,
  decided_by_type VARCHAR(5) NULL CHECK (decided_by_type IN ('owner','admin')),
  decided_by VARCHAR(191) NULL,
  decided_at TIMESTAMP(0) NULL,
  decision_note VARCHAR(500) NULL,
  created_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id),
  CONSTRAINT uq_tm_request_pending UNIQUE (bank_id, requester_teacher_id, pending_guard),
  CONSTRAINT fk_tm_request_bank FOREIGN KEY (bank_id) REFERENCES tm_question_banks (id) ON DELETE CASCADE,
  CONSTRAINT fk_tm_request_requester FOREIGN KEY (requester_teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_request_owner FOREIGN KEY (owner_teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT ck_tm_request_guard CHECK (pending_guard IS NULL OR pending_guard = 1)
);

CREATE TABLE IF NOT EXISTS tm_question_permissions (
  id BIGSERIAL NOT NULL,
  bank_id BIGINT NOT NULL CHECK (bank_id >= 0),
  grantee_teacher_id BIGINT NOT NULL CHECK (grantee_teacher_id >= 0),
  can_view SMALLINT NOT NULL DEFAULT 1,
  can_use_in_exam SMALLINT NOT NULL DEFAULT 0,
  can_edit SMALLINT NOT NULL DEFAULT 0,
  can_download SMALLINT NOT NULL DEFAULT 0,
  granted_by_type VARCHAR(5) NOT NULL CHECK (granted_by_type IN ('owner','admin')),
  granted_by VARCHAR(191) NOT NULL,
  request_id BIGINT NULL CHECK (request_id >= 0),
  starts_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  expires_at TIMESTAMP(0) NULL,
  revoked_at TIMESTAMP(0) NULL,
  revoked_by VARCHAR(191) NULL,
  revoke_reason VARCHAR(500) NULL,
  created_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id),
  CONSTRAINT uq_tm_permission UNIQUE (bank_id, grantee_teacher_id),
  CONSTRAINT fk_tm_permission_bank FOREIGN KEY (bank_id) REFERENCES tm_question_banks (id) ON DELETE CASCADE,
  CONSTRAINT fk_tm_permission_grantee FOREIGN KEY (grantee_teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_permission_request FOREIGN KEY (request_id) REFERENCES tm_access_requests (id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS tm_question_locks (
  id BIGSERIAL NOT NULL,
  target_type VARCHAR(7) NOT NULL CHECK (target_type IN ('bank','exam','teacher')),
  target_id BIGINT NOT NULL CHECK (target_id >= 0),
  reason VARCHAR(500) NULL,
  locked_by VARCHAR(191) NOT NULL,
  locked_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  unlocked_by VARCHAR(191) NULL,
  unlocked_at TIMESTAMP(0) NULL,
  active_guard SMALLINT NULL DEFAULT 1,
  PRIMARY KEY (id),
  CONSTRAINT uq_tm_lock_active UNIQUE (target_type, target_id, active_guard),
  CONSTRAINT ck_tm_lock_guard CHECK (active_guard IS NULL OR active_guard = 1)
);

CREATE TABLE IF NOT EXISTS tm_teacher_exams (
  id BIGSERIAL NOT NULL,
  teacher_id BIGINT NOT NULL CHECK (teacher_id >= 0),
  title VARCHAR(160) NOT NULL,
  description TEXT NULL,
  subject VARCHAR(120) NULL,
  class_level VARCHAR(40) NULL,
  price_paise BIGINT NOT NULL DEFAULT 1000 CHECK (price_paise >= 0),
  duration_minutes BIGINT NOT NULL DEFAULT 30 CHECK (duration_minutes >= 0),
  visibility VARCHAR(9) NOT NULL DEFAULT 'private' CHECK (visibility IN ('private','published')),
  status VARCHAR(8) NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','pending','approved','rejected')),
  review_note VARCHAR(500) NULL,
  reviewed_by VARCHAR(191) NULL,
  reviewed_at TIMESTAMP(0) NULL,
  deleted_at TIMESTAMP(0) NULL,
  created_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id),
  CONSTRAINT fk_tm_exam_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT ck_tm_exam_price CHECK (price_paise <= 10000000),
  CONSTRAINT ck_tm_exam_duration CHECK (duration_minutes BETWEEN 1 AND 600)
);

CREATE TABLE IF NOT EXISTS tm_exam_questions (
  exam_id BIGINT NOT NULL CHECK (exam_id >= 0),
  question_id BIGINT NOT NULL CHECK (question_id >= 0),
  position BIGINT NOT NULL DEFAULT 0 CHECK (position >= 0),
  added_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (exam_id, question_id),
  CONSTRAINT fk_tm_examq_exam FOREIGN KEY (exam_id) REFERENCES tm_teacher_exams (id) ON DELETE CASCADE,
  CONSTRAINT fk_tm_examq_question FOREIGN KEY (question_id) REFERENCES tm_questions (id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS tm_exam_payments (
  id BIGSERIAL NOT NULL,
  exam_id BIGINT NOT NULL CHECK (exam_id >= 0),
  student_id BIGINT NOT NULL CHECK (student_id >= 0),
  teacher_id BIGINT NOT NULL CHECK (teacher_id >= 0),
  amount_paise BIGINT NOT NULL CHECK (amount_paise >= 0),
  currency CHAR(3) NOT NULL DEFAULT 'INR',
  provider VARCHAR(8) NOT NULL CHECK (provider IN ('upi','razorpay','phonepe','mock')),
  provider_order_id VARCHAR(191) NOT NULL,
  provider_payment_id VARCHAR(191) NULL,
  utr VARCHAR(40) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'created' CHECK (status IN ('created','pending_verification','success','failed','refunded')),
  failure_reason VARCHAR(255) NULL,
  verified_by VARCHAR(191) NULL,
  verified_at TIMESTAMP(0) NULL,
  refunded_paise BIGINT NOT NULL DEFAULT 0 CHECK (refunded_paise >= 0),
  refunded_at TIMESTAMP(0) NULL,
  created_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id),
  CONSTRAINT uq_tm_payment_order UNIQUE (provider, provider_order_id),
  CONSTRAINT uq_tm_payment_gateway_id UNIQUE (provider, provider_payment_id),
  CONSTRAINT uq_tm_payment_utr UNIQUE (utr),
  CONSTRAINT fk_tm_payment_exam FOREIGN KEY (exam_id) REFERENCES tm_teacher_exams (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_payment_student FOREIGN KEY (student_id) REFERENCES tm_students (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_payment_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT ck_tm_payment_amount CHECK (amount_paise > 0 AND refunded_paise <= amount_paise)
);

CREATE TABLE IF NOT EXISTS tm_exam_attempts (
  id BIGSERIAL NOT NULL,
  exam_id BIGINT NOT NULL CHECK (exam_id >= 0),
  student_id BIGINT NOT NULL CHECK (student_id >= 0),
  payment_id BIGINT NULL CHECK (payment_id >= 0),
  question_ids_json TEXT NOT NULL,
  answers_json TEXT NULL,
  score NUMERIC(8,2) NULL,
  total NUMERIC(8,2) NULL,
  started_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  submitted_at TIMESTAMP(0) NULL,
  PRIMARY KEY (id),
  CONSTRAINT fk_tm_attempt_exam FOREIGN KEY (exam_id) REFERENCES tm_teacher_exams (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_attempt_student FOREIGN KEY (student_id) REFERENCES tm_students (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_attempt_payment FOREIGN KEY (payment_id) REFERENCES tm_exam_payments (id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS tm_commission_settings (
  id BIGSERIAL NOT NULL,
  scope VARCHAR(7) NOT NULL DEFAULT 'global' CHECK (scope IN ('global','teacher','exam')),
  scope_id BIGINT NOT NULL DEFAULT 0 CHECK (scope_id >= 0),
  teacher_bp BIGINT NULL CHECK (teacher_bp >= 0),
  default_price_paise BIGINT NULL CHECK (default_price_paise >= 0),
  min_withdrawal_paise BIGINT NULL CHECK (min_withdrawal_paise >= 0),
  is_current SMALLINT NULL DEFAULT 1,
  note VARCHAR(255) NULL,
  created_by VARCHAR(191) NOT NULL,
  created_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id),
  CONSTRAINT uq_tm_setting_current UNIQUE (scope, scope_id, is_current),
  CONSTRAINT ck_tm_setting_bp CHECK (teacher_bp IS NULL OR teacher_bp <= 10000),
  CONSTRAINT ck_tm_setting_current CHECK (is_current IS NULL OR is_current = 1)
);

CREATE TABLE IF NOT EXISTS tm_teacher_commissions (
  id BIGSERIAL NOT NULL,
  payment_id BIGINT NOT NULL CHECK (payment_id >= 0),
  teacher_id BIGINT NOT NULL CHECK (teacher_id >= 0),
  exam_id BIGINT NOT NULL CHECK (exam_id >= 0),
  kind VARCHAR(8) NOT NULL DEFAULT 'credit' CHECK (kind IN ('credit','reversal')),
  gross_paise INTEGER NOT NULL,
  teacher_bp BIGINT NOT NULL CHECK (teacher_bp >= 0),
  teacher_paise INTEGER NOT NULL,
  platform_paise INTEGER NOT NULL,
  wallet_txn_id BIGINT NULL CHECK (wallet_txn_id >= 0),
  created_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id),
  CONSTRAINT uq_tm_commission_once UNIQUE (payment_id, kind),
  CONSTRAINT fk_tm_commission_payment FOREIGN KEY (payment_id) REFERENCES tm_exam_payments (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_commission_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_commission_exam FOREIGN KEY (exam_id) REFERENCES tm_teacher_exams (id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS tm_wallets (
  id BIGSERIAL NOT NULL,
  teacher_id BIGINT NOT NULL CHECK (teacher_id >= 0),
  balance_paise BIGINT NOT NULL DEFAULT 0,
  reserved_paise BIGINT NOT NULL DEFAULT 0,
  total_earned_paise BIGINT NOT NULL DEFAULT 0,
  total_withdrawn_paise BIGINT NOT NULL DEFAULT 0,
  total_adjusted_paise BIGINT NOT NULL DEFAULT 0,
  version BIGINT NOT NULL DEFAULT 0 CHECK (version >= 0),
  created_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id),
  CONSTRAINT uq_tm_wallet_teacher UNIQUE (teacher_id),
  CONSTRAINT fk_tm_wallet_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT ck_tm_wallet_reserved CHECK (reserved_paise >= 0)
);

CREATE TABLE IF NOT EXISTS tm_wallet_transactions (
  id BIGSERIAL NOT NULL,
  wallet_id BIGINT NOT NULL CHECK (wallet_id >= 0),
  teacher_id BIGINT NOT NULL CHECK (teacher_id >= 0),
  txn_type VARCHAR(19) NOT NULL CHECK (txn_type IN ('commission','commission_reversal','withdrawal_hold','withdrawal_release','withdrawal_payout','adjustment')),
  balance_change BIGINT NOT NULL,
  reserved_change BIGINT NOT NULL DEFAULT 0,
  balance_after BIGINT NOT NULL,
  reserved_after BIGINT NOT NULL,
  reference_type VARCHAR(40) NOT NULL,
  reference_id BIGINT NOT NULL CHECK (reference_id >= 0),
  idempotency_key VARCHAR(191) NOT NULL,
  description VARCHAR(255) NOT NULL,
  created_by VARCHAR(191) NOT NULL,
  created_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id),
  CONSTRAINT uq_tm_wallet_txn_once UNIQUE (idempotency_key),
  CONSTRAINT fk_tm_wallet_txn_wallet FOREIGN KEY (wallet_id) REFERENCES tm_wallets (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_wallet_txn_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS tm_wallet_ledger (
  id BIGSERIAL NOT NULL,
  txn_id BIGINT NOT NULL CHECK (txn_id >= 0),
  account VARCHAR(100) NOT NULL,
  teacher_id BIGINT NULL CHECK (teacher_id >= 0),
  direction VARCHAR(6) NOT NULL CHECK (direction IN ('debit','credit')),
  amount_paise BIGINT NOT NULL CHECK (amount_paise >= 0),
  created_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id),
  CONSTRAINT fk_tm_ledger_txn FOREIGN KEY (txn_id) REFERENCES tm_wallet_transactions (id) ON DELETE RESTRICT,
  CONSTRAINT ck_tm_ledger_amount CHECK (amount_paise > 0)
);

CREATE TABLE IF NOT EXISTS tm_payout_accounts (
  id BIGSERIAL NOT NULL,
  teacher_id BIGINT NOT NULL CHECK (teacher_id >= 0),
  method VARCHAR(4) NOT NULL CHECK (method IN ('upi','bank')),
  label VARCHAR(60) NULL,
  upi_id VARCHAR(100) NULL,
  account_holder VARCHAR(120) NULL,
  account_number_enc TEXT NULL,
  account_last4 CHAR(4) NULL,
  ifsc CHAR(11) NULL,
  bank_name VARCHAR(120) NULL,
  is_default SMALLINT NOT NULL DEFAULT 0,
  status VARCHAR(7) NOT NULL DEFAULT 'active' CHECK (status IN ('active','removed')),
  provider_fund_account_id VARCHAR(100) NULL,
  created_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id),
  CONSTRAINT fk_tm_payout_account_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS tm_withdrawal_requests (
  id BIGSERIAL NOT NULL,
  teacher_id BIGINT NOT NULL CHECK (teacher_id >= 0),
  wallet_id BIGINT NOT NULL CHECK (wallet_id >= 0),
  payout_account_id BIGINT NOT NULL CHECK (payout_account_id >= 0),
  amount_paise BIGINT NOT NULL CHECK (amount_paise >= 0),
  method VARCHAR(4) NOT NULL CHECK (method IN ('upi','bank')),
  account_snapshot VARCHAR(255) NOT NULL,
  status VARCHAR(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','approved','processing','paid','rejected','cancelled','failed')),
  teacher_note VARCHAR(255) NULL,
  admin_note VARCHAR(500) NULL,
  decided_by VARCHAR(191) NULL,
  decided_at TIMESTAMP(0) NULL,
  reference_id VARCHAR(100) NULL,
  paid_at TIMESTAMP(0) NULL,
  idempotency_key VARCHAR(191) NOT NULL,
  created_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id),
  CONSTRAINT uq_tm_withdrawal_once UNIQUE (idempotency_key),
  CONSTRAINT fk_tm_withdrawal_teacher FOREIGN KEY (teacher_id) REFERENCES tm_teacher_profiles (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_withdrawal_wallet FOREIGN KEY (wallet_id) REFERENCES tm_wallets (id) ON DELETE RESTRICT,
  CONSTRAINT fk_tm_withdrawal_account FOREIGN KEY (payout_account_id) REFERENCES tm_payout_accounts (id) ON DELETE RESTRICT,
  CONSTRAINT ck_tm_withdrawal_amount CHECK (amount_paise > 0)
);

CREATE TABLE IF NOT EXISTS tm_payout_transactions (
  id BIGSERIAL NOT NULL,
  withdrawal_id BIGINT NOT NULL CHECK (withdrawal_id >= 0),
  provider VARCHAR(9) NOT NULL CHECK (provider IN ('manual','mock','razorpayx')),
  provider_payout_id VARCHAR(191) NULL,
  amount_paise BIGINT NOT NULL CHECK (amount_paise >= 0),
  status VARCHAR(10) NOT NULL DEFAULT 'initiated' CHECK (status IN ('initiated','processing','success','failed')),
  reference_id VARCHAR(100) NULL,
  operator VARCHAR(191) NOT NULL,
  confirmed_by VARCHAR(191) NULL,
  failure_reason VARCHAR(255) NULL,
  response_excerpt VARCHAR(1000) NULL,
  created_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  updated_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id),
  CONSTRAINT uq_tm_payout_provider_id UNIQUE (provider, provider_payout_id),
  CONSTRAINT fk_tm_payout_withdrawal FOREIGN KEY (withdrawal_id) REFERENCES tm_withdrawal_requests (id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS tm_admin_audit_logs (
  id BIGSERIAL NOT NULL,
  actor_type VARCHAR(7) NOT NULL CHECK (actor_type IN ('admin','teacher','student','system','service')),
  actor_id VARCHAR(191) NOT NULL,
  action VARCHAR(60) NOT NULL,
  target_type VARCHAR(40) NOT NULL,
  target_id VARCHAR(64) NOT NULL,
  details TEXT NULL,
  ip VARCHAR(45) NULL,
  user_agent VARCHAR(255) NULL,
  prev_hash CHAR(64) NOT NULL,
  entry_hash CHAR(64) NOT NULL,
  created_at TIMESTAMP(0) NOT NULL,
  PRIMARY KEY (id)
);

CREATE TABLE IF NOT EXISTS tm_notifications (
  id BIGSERIAL NOT NULL,
  recipient_type VARCHAR(7) NOT NULL CHECK (recipient_type IN ('admin','teacher')),
  recipient_id BIGINT NOT NULL DEFAULT 0 CHECK (recipient_id >= 0),
  title VARCHAR(160) NOT NULL,
  body VARCHAR(500) NULL,
  link VARCHAR(255) NULL,
  read_at TIMESTAMP(0) NULL,
  created_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id)
);

CREATE TABLE IF NOT EXISTS tm_webhook_events (
  id BIGSERIAL NOT NULL,
  provider VARCHAR(20) NOT NULL,
  event_id VARCHAR(191) NOT NULL,
  event_type VARCHAR(60) NOT NULL,
  payload_sha256 CHAR(64) NOT NULL,
  status VARCHAR(9) NOT NULL DEFAULT 'processed' CHECK (status IN ('processed','ignored','error')),
  error VARCHAR(255) NULL,
  received_at TIMESTAMP(0) NOT NULL DEFAULT (now() AT TIME ZONE 'UTC'),
  PRIMARY KEY (id),
  CONSTRAINT uq_tm_webhook_once UNIQUE (provider, event_id)
);

CREATE TABLE IF NOT EXISTS tm_rate_limits (
  bucket CHAR(64) NOT NULL,
  window_start BIGINT NOT NULL CHECK (window_start >= 0),
  hits BIGINT NOT NULL DEFAULT 0 CHECK (hits >= 0),
  PRIMARY KEY (bucket, window_start)
);

CREATE INDEX IF NOT EXISTS ix_tm_bank_teacher ON tm_question_banks (teacher_id);

CREATE INDEX IF NOT EXISTS ix_tm_question_teacher ON tm_questions (teacher_id);

CREATE INDEX IF NOT EXISTS ix_tm_request_owner ON tm_access_requests (owner_teacher_id, status);

CREATE INDEX IF NOT EXISTS ix_tm_request_requester ON tm_access_requests (requester_teacher_id, status);

CREATE INDEX IF NOT EXISTS ix_tm_permission_grantee ON tm_question_permissions (grantee_teacher_id);

CREATE INDEX IF NOT EXISTS ix_tm_exam_teacher ON tm_teacher_exams (teacher_id);

CREATE INDEX IF NOT EXISTS ix_tm_examq_question ON tm_exam_questions (question_id);

CREATE INDEX IF NOT EXISTS ix_tm_payment_exam_student ON tm_exam_payments (exam_id, student_id, status);

CREATE INDEX IF NOT EXISTS ix_tm_payment_teacher ON tm_exam_payments (teacher_id, status);

CREATE INDEX IF NOT EXISTS ix_tm_attempt_exam ON tm_exam_attempts (exam_id);

CREATE INDEX IF NOT EXISTS ix_tm_attempt_student ON tm_exam_attempts (student_id);

CREATE INDEX IF NOT EXISTS ix_tm_commission_teacher ON tm_teacher_commissions (teacher_id, created_at);

CREATE INDEX IF NOT EXISTS ix_tm_commission_exam ON tm_teacher_commissions (exam_id);

CREATE INDEX IF NOT EXISTS ix_tm_wallet_txn_wallet ON tm_wallet_transactions (wallet_id, id);

CREATE INDEX IF NOT EXISTS ix_tm_wallet_txn_ref ON tm_wallet_transactions (reference_type, reference_id);

CREATE INDEX IF NOT EXISTS ix_tm_ledger_txn ON tm_wallet_ledger (txn_id);

CREATE INDEX IF NOT EXISTS ix_tm_ledger_account ON tm_wallet_ledger (account);

CREATE INDEX IF NOT EXISTS ix_tm_payout_account_teacher ON tm_payout_accounts (teacher_id, status);

CREATE INDEX IF NOT EXISTS ix_tm_withdrawal_teacher ON tm_withdrawal_requests (teacher_id, status);

CREATE INDEX IF NOT EXISTS ix_tm_withdrawal_status ON tm_withdrawal_requests (status, created_at);

CREATE INDEX IF NOT EXISTS ix_tm_payout_withdrawal ON tm_payout_transactions (withdrawal_id);

CREATE INDEX IF NOT EXISTS ix_tm_audit_action ON tm_admin_audit_logs (action);

CREATE INDEX IF NOT EXISTS ix_tm_audit_target ON tm_admin_audit_logs (target_type, target_id);

CREATE INDEX IF NOT EXISTS ix_tm_audit_actor ON tm_admin_audit_logs (actor_type, actor_id);

CREATE INDEX IF NOT EXISTS ix_tm_audit_time ON tm_admin_audit_logs (created_at);

CREATE INDEX IF NOT EXISTS ix_tm_notification_recipient ON tm_notifications (recipient_type, recipient_id, read_at);

CREATE INDEX IF NOT EXISTS ix_tm_teacher_status      ON tm_teacher_profiles (status, created_at);

CREATE INDEX IF NOT EXISTS ix_tm_bank_teacher_status ON tm_question_banks (teacher_id, status, updated_at);

CREATE INDEX IF NOT EXISTS ix_tm_bank_subject        ON tm_question_banks (subject, class_level);

CREATE INDEX IF NOT EXISTS ix_tm_question_status     ON tm_questions (status, created_at);

CREATE INDEX IF NOT EXISTS ix_tm_question_bank_list  ON tm_questions (bank_id, deleted_at, status);

CREATE INDEX IF NOT EXISTS ix_tm_question_difficulty ON tm_questions (difficulty);

CREATE INDEX IF NOT EXISTS ix_tm_permission_expiry   ON tm_question_permissions (expires_at, revoked_at);

CREATE INDEX IF NOT EXISTS ix_tm_request_status      ON tm_access_requests (status, created_at);

CREATE INDEX IF NOT EXISTS ix_tm_lock_target         ON tm_question_locks (target_type, target_id, locked_at);

CREATE INDEX IF NOT EXISTS ix_tm_exam_status         ON tm_teacher_exams (status, visibility, deleted_at);

CREATE INDEX IF NOT EXISTS ix_tm_payment_status_time ON tm_exam_payments (status, created_at);

CREATE INDEX IF NOT EXISTS ix_tm_payment_student     ON tm_exam_payments (student_id, created_at);

CREATE INDEX IF NOT EXISTS ix_tm_attempt_exam_time   ON tm_exam_attempts (exam_id, submitted_at);

CREATE INDEX IF NOT EXISTS ix_tm_commission_time     ON tm_teacher_commissions (created_at);

CREATE INDEX IF NOT EXISTS ix_tm_wallet_txn_teacher  ON tm_wallet_transactions (teacher_id, created_at);

CREATE INDEX IF NOT EXISTS ix_tm_wallet_txn_type     ON tm_wallet_transactions (txn_type, created_at);

CREATE INDEX IF NOT EXISTS ix_tm_ledger_teacher      ON tm_wallet_ledger (teacher_id, account);

CREATE INDEX IF NOT EXISTS ix_tm_payout_status       ON tm_payout_transactions (status, created_at);

CREATE INDEX IF NOT EXISTS ix_tm_notification_time   ON tm_notifications (created_at);

CREATE INDEX IF NOT EXISTS ix_tm_rate_window         ON tm_rate_limits (window_start);

INSERT INTO tm_commission_settings (scope, scope_id, teacher_bp, default_price_paise, min_withdrawal_paise, is_current, note, created_by)
VALUES ('global', 0, 3000, 1000, 10000, 1, 'Default: teacher 30 %, platform 70 %', 'system:install') ON CONFLICT DO NOTHING;

CREATE OR REPLACE FUNCTION tm_touch_updated_at() RETURNS trigger AS $$ BEGIN NEW.updated_at := (now() AT TIME ZONE 'UTC'); RETURN NEW; END $$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS tm_touch_tm_teacher_profiles ON tm_teacher_profiles;

CREATE TRIGGER tm_touch_tm_teacher_profiles BEFORE UPDATE ON tm_teacher_profiles FOR EACH ROW EXECUTE PROCEDURE tm_touch_updated_at();

DROP TRIGGER IF EXISTS tm_touch_tm_students ON tm_students;

CREATE TRIGGER tm_touch_tm_students BEFORE UPDATE ON tm_students FOR EACH ROW EXECUTE PROCEDURE tm_touch_updated_at();

DROP TRIGGER IF EXISTS tm_touch_tm_question_banks ON tm_question_banks;

CREATE TRIGGER tm_touch_tm_question_banks BEFORE UPDATE ON tm_question_banks FOR EACH ROW EXECUTE PROCEDURE tm_touch_updated_at();

DROP TRIGGER IF EXISTS tm_touch_tm_questions ON tm_questions;

CREATE TRIGGER tm_touch_tm_questions BEFORE UPDATE ON tm_questions FOR EACH ROW EXECUTE PROCEDURE tm_touch_updated_at();

DROP TRIGGER IF EXISTS tm_touch_tm_access_requests ON tm_access_requests;

CREATE TRIGGER tm_touch_tm_access_requests BEFORE UPDATE ON tm_access_requests FOR EACH ROW EXECUTE PROCEDURE tm_touch_updated_at();

DROP TRIGGER IF EXISTS tm_touch_tm_question_permissions ON tm_question_permissions;

CREATE TRIGGER tm_touch_tm_question_permissions BEFORE UPDATE ON tm_question_permissions FOR EACH ROW EXECUTE PROCEDURE tm_touch_updated_at();

DROP TRIGGER IF EXISTS tm_touch_tm_teacher_exams ON tm_teacher_exams;

CREATE TRIGGER tm_touch_tm_teacher_exams BEFORE UPDATE ON tm_teacher_exams FOR EACH ROW EXECUTE PROCEDURE tm_touch_updated_at();

DROP TRIGGER IF EXISTS tm_touch_tm_exam_payments ON tm_exam_payments;

CREATE TRIGGER tm_touch_tm_exam_payments BEFORE UPDATE ON tm_exam_payments FOR EACH ROW EXECUTE PROCEDURE tm_touch_updated_at();

DROP TRIGGER IF EXISTS tm_touch_tm_wallets ON tm_wallets;

CREATE TRIGGER tm_touch_tm_wallets BEFORE UPDATE ON tm_wallets FOR EACH ROW EXECUTE PROCEDURE tm_touch_updated_at();

DROP TRIGGER IF EXISTS tm_touch_tm_payout_accounts ON tm_payout_accounts;

CREATE TRIGGER tm_touch_tm_payout_accounts BEFORE UPDATE ON tm_payout_accounts FOR EACH ROW EXECUTE PROCEDURE tm_touch_updated_at();

DROP TRIGGER IF EXISTS tm_touch_tm_withdrawal_requests ON tm_withdrawal_requests;

CREATE TRIGGER tm_touch_tm_withdrawal_requests BEFORE UPDATE ON tm_withdrawal_requests FOR EACH ROW EXECUTE PROCEDURE tm_touch_updated_at();

DROP TRIGGER IF EXISTS tm_touch_tm_payout_transactions ON tm_payout_transactions;

CREATE TRIGGER tm_touch_tm_payout_transactions BEFORE UPDATE ON tm_payout_transactions FOR EACH ROW EXECUTE PROCEDURE tm_touch_updated_at();

CREATE OR REPLACE FUNCTION tm_append_only() RETURNS trigger AS $$ BEGIN RAISE EXCEPTION '% is append-only', TG_TABLE_NAME; END $$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS tm_ledger_no_update ON tm_wallet_ledger;

CREATE TRIGGER tm_ledger_no_update BEFORE UPDATE ON tm_wallet_ledger FOR EACH ROW EXECUTE PROCEDURE tm_append_only();

DROP TRIGGER IF EXISTS tm_ledger_no_delete ON tm_wallet_ledger;

CREATE TRIGGER tm_ledger_no_delete BEFORE DELETE ON tm_wallet_ledger FOR EACH ROW EXECUTE PROCEDURE tm_append_only();

DROP TRIGGER IF EXISTS tm_wallet_txn_no_update ON tm_wallet_transactions;

CREATE TRIGGER tm_wallet_txn_no_update BEFORE UPDATE ON tm_wallet_transactions FOR EACH ROW EXECUTE PROCEDURE tm_append_only();

DROP TRIGGER IF EXISTS tm_wallet_txn_no_delete ON tm_wallet_transactions;

CREATE TRIGGER tm_wallet_txn_no_delete BEFORE DELETE ON tm_wallet_transactions FOR EACH ROW EXECUTE PROCEDURE tm_append_only();

DROP TRIGGER IF EXISTS tm_audit_no_update ON tm_admin_audit_logs;

CREATE TRIGGER tm_audit_no_update BEFORE UPDATE ON tm_admin_audit_logs FOR EACH ROW EXECUTE PROCEDURE tm_append_only();

DROP TRIGGER IF EXISTS tm_audit_no_delete ON tm_admin_audit_logs;

CREATE TRIGGER tm_audit_no_delete BEFORE DELETE ON tm_admin_audit_logs FOR EACH ROW EXECUTE PROCEDURE tm_append_only();

-- -------------------------------------------------------------------------------------
-- 3. Withdrawal approvals (html_site/teacher_withdrawal_system.php)
-- -------------------------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS teacher_payment_details (
  id BIGSERIAL,
  teacher_id VARCHAR(191) NOT NULL,
  upi_id VARCHAR(100) NOT NULL DEFAULT '',
  upi_mobile VARCHAR(15) NOT NULL DEFAULT '',
  qr_file VARCHAR(64) NOT NULL DEFAULT '',
  qr_mime VARCHAR(20) NOT NULL DEFAULT '',
  account_holder VARCHAR(150) NOT NULL DEFAULT '',
  account_number VARCHAR(40) NOT NULL DEFAULT '',
  ifsc VARCHAR(20) NOT NULL DEFAULT '',
  bank_name VARCHAR(100) NOT NULL DEFAULT '',
  is_current SMALLINT NOT NULL DEFAULT 1,
  created_by VARCHAR(191) NOT NULL DEFAULT '',
  created_at TIMESTAMP(0) NOT NULL,
  PRIMARY KEY (id)
);

CREATE INDEX IF NOT EXISTS tpd_teacher ON teacher_payment_details (teacher_id, is_current);

CREATE TABLE IF NOT EXISTS teacher_withdrawal_requests (
  id BIGSERIAL,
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
  decided_at TIMESTAMP(0) NULL,
  paid_at TIMESTAMP(0) NULL,
  created_at TIMESTAMP(0) NOT NULL,
  updated_at TIMESTAMP(0) NOT NULL,
  PRIMARY KEY (id),
  CONSTRAINT twr_details_fk FOREIGN KEY (details_id) REFERENCES teacher_payment_details (id),
  CONSTRAINT twr_amount_ck CHECK (amount_paise > 0)
);

CREATE UNIQUE INDEX IF NOT EXISTS twr_wallet_ref ON teacher_withdrawal_requests (wallet_ref);

CREATE UNIQUE INDEX IF NOT EXISTS twr_active ON teacher_withdrawal_requests (active_key);

CREATE INDEX IF NOT EXISTS twr_teacher ON teacher_withdrawal_requests (teacher_id, created_at);

CREATE INDEX IF NOT EXISTS twr_status ON teacher_withdrawal_requests (status);

CREATE TABLE IF NOT EXISTS teacher_withdrawal_history (
  id BIGSERIAL,
  request_id BIGINT NULL,
  teacher_id VARCHAR(191) NOT NULL,
  actor VARCHAR(191) NOT NULL,
  actor_role VARCHAR(10) NOT NULL,
  action VARCHAR(30) NOT NULL,
  from_status VARCHAR(20) NOT NULL DEFAULT '',
  to_status VARCHAR(20) NOT NULL DEFAULT '',
  note VARCHAR(500) NOT NULL DEFAULT '',
  notified SMALLINT NOT NULL DEFAULT 0,
  ip VARCHAR(45) NOT NULL DEFAULT '',
  created_at TIMESTAMP(0) NOT NULL,
  PRIMARY KEY (id),
  CONSTRAINT twh_request_fk FOREIGN KEY (request_id) REFERENCES teacher_withdrawal_requests (id)
);

CREATE INDEX IF NOT EXISTS twh_request ON teacher_withdrawal_history (request_id);

CREATE INDEX IF NOT EXISTS twh_teacher ON teacher_withdrawal_history (teacher_id, created_at);

CREATE TABLE IF NOT EXISTS teacher_payment_receipts (
  id BIGSERIAL,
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
  created_at TIMESTAMP(0) NOT NULL,
  PRIMARY KEY (id),
  CONSTRAINT tpr_request_fk FOREIGN KEY (request_id) REFERENCES teacher_withdrawal_requests (id)
);

CREATE UNIQUE INDEX IF NOT EXISTS tpr_request ON teacher_payment_receipts (request_id);

CREATE UNIQUE INDEX IF NOT EXISTS tpr_reference ON teacher_payment_receipts (reference_key);

CREATE INDEX IF NOT EXISTS tpr_teacher ON teacher_payment_receipts (teacher_id);
-- End of file (tables only).
