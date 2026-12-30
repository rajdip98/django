-- =====================================================================
-- Teacher Enterprise Module: extra indexes for the dashboards and lists.
-- Run after teacher_module_schema.sql. The keys needed for uniqueness and
-- foreign keys are already in the schema; these make searching, sorting
-- and the money reports fast on large tables.
-- If an index already exists MySQL answers "Duplicate key name": that is
-- harmless, the installer and the tests skip it. To re-run it with the
-- mysql command line, add --force:  mysql --force DBNAME < indexes.sql
-- =====================================================================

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
