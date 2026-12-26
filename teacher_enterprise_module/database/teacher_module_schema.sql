-- =====================================================================
-- Teacher Enterprise Module: database schema
-- MySQL 5.7+ / MySQL 8 / MariaDB 10.3+ (InnoDB, utf8mb4).
-- Creates ONLY tables whose names start with tm_. It never touches the
-- existing website's tables. Safe to run twice (IF NOT EXISTS).
-- Money is stored in paise (1 rupee = 100 paise) as whole numbers.
-- Percentages are stored in basis points (3000 = 30.00 %).
-- All times are UTC; the pages show Indian time.
-- Import order: 1) this file  2) indexes.sql  3) demo_data.sql (optional)
-- =====================================================================

SET NAMES utf8mb4;

-- ---------------------------------------------------------------------
-- People
-- ---------------------------------------------------------------------

-- One row per teacher. external_user_id links the teacher to the user of
-- the existing portal (filled by the authentication adapter).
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

-- Students known to the module (a mirror of the portal's registered
-- students, filled by the adapter). A row with status 'active' means the
-- student has completed registration.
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

-- ---------------------------------------------------------------------
-- Question vault
-- ---------------------------------------------------------------------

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

-- A teacher's request to use another teacher's question bank.
-- pending_guard is 1 while the request waits and NULL afterwards, so the
-- unique key allows only one waiting request per bank and teacher.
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

-- What one teacher may do with another teacher's bank. One row per bank and
-- teacher; revoking keeps the row (revoked_at) for the record.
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

-- Admin locks on a question bank, an exam, or everything of one teacher.
-- Locks always win over teacher permissions. active_guard: 1 while active.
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

-- ---------------------------------------------------------------------
-- Exams
-- ---------------------------------------------------------------------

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

-- A student's payment for one exam. Only status 'success' (verified by a
-- signed gateway notification or by the admin for a UPI transfer) earns a
-- commission. The unique keys stop the same gateway payment twice.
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

-- ---------------------------------------------------------------------
-- Money: commissions, wallets, double-entry ledger, withdrawals
-- ---------------------------------------------------------------------

-- Commission settings. A change adds a new row and switches the old one
-- off (is_current NULL), so the history stays. scope 'global' has
-- scope_id 0; 'teacher' and 'exam' override the percentage.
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

-- One wallet per teacher. The numbers here are a cache that only the
-- wallet engine changes, in the same database transaction as the ledger
-- lines; the ledger is the truth (see wallet reconciliation).
--   balance_paise  = money the teacher owns (available + reserved)
--   reserved_paise = held for withdrawals that are not paid yet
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

-- Every change to a wallet, as the teacher sees it (append-only).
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

-- Double-entry ledger (append-only). Every wallet transaction writes two or
-- more lines whose debits equal their credits. Accounts:
--   teacher:{id}:available   teacher:{id}:reserved      (what the platform owes)
--   platform:gateway         money received from students
--   platform:revenue         the platform's share
--   platform:adjustments     manual corrections by the admin
--   platform:payouts         money paid out to teachers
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

-- Where a teacher wants the money sent. The full bank account number is
-- stored encrypted (AES-256-GCM with a key from the configuration).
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

-- One row per attempt to send a withdrawal (manual transfer, mock in
-- development, or RazorpayX). Success only after confirmation.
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

-- ---------------------------------------------------------------------
-- Audit, notifications, protection
-- ---------------------------------------------------------------------

-- Append-only audit trail. entry_hash = HMAC of the row and the previous
-- row's hash, so a changed or removed row breaks the chain (see the
-- "Check the chain" button on the Audit logs page).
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

-- recipient_type 'admin' with recipient_id 0 = every admin.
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

-- Gateway notifications already handled (stops double processing).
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

-- ---------------------------------------------------------------------
-- Default settings: teacher 30 %, exam price ₹10, smallest withdrawal ₹100
-- ---------------------------------------------------------------------
INSERT IGNORE INTO tm_commission_settings (scope, scope_id, teacher_bp, default_price_paise, min_withdrawal_paise, is_current, note, created_by)
VALUES ('global', 0, 3000, 1000, 10000, 1, 'Default: teacher 30 %, platform 70 %', 'system:install');

-- ---------------------------------------------------------------------
-- Append-only protection. The database itself refuses to change or delete
-- ledger lines, wallet transactions and audit rows. (Needs the TRIGGER
-- privilege; if your host refuses it, the module still never changes
-- these rows, but the extra database guard is missing.)
-- ---------------------------------------------------------------------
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
