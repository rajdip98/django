-- ==============================================================================================================
-- Student Cart Online (studentcartonline.in): the database for Apache Cassandra, schema version 21, tables only (no data).
-- Made by html_site/db-copies.php (php deploy/make_all_databases.php writes it again after a change of the tables).
-- ==============================================================================================================
-- HOW TO USE IT
--  1. Apache Cassandra 5 (or DataStax Astra DB: make the keyspace "studentcartonline" there and leave out the CREATE KEYSPACE line).
--  2. cqlsh -f this file   (Astra: open the CQL Console and paste the file).
--     It makes the keyspace "studentcartonline" with one table per table of the website. The first column of each primary
--     key is the partition key; search indexes (SAI) are made for the columns the website looks rows up by.
--     The replication factor is 1 (one server); on a cluster, ALTER KEYSPACE it to 3.
--
-- TABLES
--  The website (html_site/site-db.php):
--    site_meta                    The database's own notes: its version (schema), when it was made, the next ex…
--    site_students                Student accounts (register.php). Students log in with their email and passwor…
--    site_exams                   Exams written in Admin → Exams.
--    site_questions               The questions of each exam.
--    site_attempts                Every exam a student started or finished, with the questions they got and the…
--    site_messages                Messages sent with the contact page form.
--    site_registrations           Every registration form sent (a copy, kept even if the account is removed).
--    site_certificates            Certificates (Admin → Certificates). Anyone can check one at certificate.php …
--    site_replies                 Replies to contact messages: the AI's drafts and the emails sent.
--    site_products                Shop items: e-books, notes, question banks and video courses (Admin → Shop, A…
--    site_orders                  Shop orders and exam fees. The download or exam opens only when the payment i…
--    site_wallets                 The wallet (Admin → Wallet): what each student has in it.
--    site_wallet_tx               Every change to a wallet: money added, spent, given back or changed by the ad…
--    site_refunds                 Money given back for an order (Shop → Refunds & returns), asked for by the st…
--    site_slides                  The home page's sliders (Admin → Settings → Home page sliders).
--    site_chats                   The "Ask us" chat on the website (chat.php; Admin → AI Assistant → Website ch…
--    site_auto_log                What the AI automation did by itself (Admin → AI Automation → Activity).
--    site_feedback                The AI's feedback for a student on a finished exam (shown with the result).
--    site_signins                 The admin's sign-in history: passwords, emailed codes, trusted browsers and s…
--    site_trusted                 Browsers an admin trusted for 30 days after typing the emailed code.
--    site_payment_claims          UTRs and screenshots that paid for an order: each can pay for one order only.
--    site_school_items            The lists in Admin → School: classes, sections and subjects.
--    site_groups                  Student groups (Admin → School → Groups); an exam can be given to some groups…
--    site_group_members           Who is in each group.
--    site_staff                   System admins, teachers and office staff who sign in to the admin with their …
--    site_parents                 Parents who sign in to the parent portal (parent.php); their children give th…
--    site_library                 The study library (library.php): PDFs of books, notes and question banks the …
--    site_notices                 The notice board (notices.php): notices, events, holidays and exam dates.
--    site_inbox                   Messages from the teachers to students (My account → Messages, and by email).
--    site_inbox_read              Which student has opened which message.
--    site_exam_share              Exam sharing (Exam Vault): each exam's share code and the admin's lock.
--    site_exam_access             Which teacher asked for, or may read, another person's exam (Exam Vault → Sha…
--    site_earnings                Teacher earnings: the teacher's share of each paid exam fee (and the share ta…
--    site_payouts                 Payouts the teachers ask for from their earnings (Admin → Teacher earnings).
--  Teacher Enterprise (teacher_enterprise_module): tables starting with tm_:
--    tm_teacher_profiles
--    tm_students
--    tm_question_banks
--    tm_questions
--    tm_access_requests
--    tm_question_permissions
--    tm_question_locks
--    tm_teacher_exams
--    tm_exam_questions
--    tm_exam_payments
--    tm_exam_attempts
--    tm_commission_settings
--    tm_teacher_commissions
--    tm_wallets
--    tm_wallet_transactions
--    tm_wallet_ledger
--    tm_payout_accounts
--    tm_withdrawal_requests
--    tm_payout_transactions
--    tm_admin_audit_logs
--    tm_notifications
--    tm_webhook_events
--    tm_rate_limits
--  Withdrawal approvals (html_site/teacher_withdrawal_system.php):
--    teacher_payment_details
--    teacher_withdrawal_requests
--    teacher_withdrawal_history
--    teacher_payment_receipts
-- ==============================================================================================================

CREATE KEYSPACE IF NOT EXISTS studentcartonline WITH replication = {'class': 'SimpleStrategy', 'replication_factor': 1};
USE studentcartonline;

-- site_meta
CREATE TABLE IF NOT EXISTS "site_meta" (
  "name" text,
  "value" text,
  PRIMARY KEY (("name"))
) WITH comment = 'The database''s own notes: its version (schema), when it was made, the next exam number.';

-- site_students
CREATE TABLE IF NOT EXISTS "site_students" (
  "email" text,
  "first_name" text,
  "last_name" text,
  "phone" text,
  "learner_type" text,
  "board" text,
  "class_level" text,
  "institution" text,
  "guardian_email" text,
  "password_hash" text,
  "reset_hash" text,
  "reset_until" bigint,
  "created_at" timestamp,
  "section" text,
  "subject" text,
  "chapter" text,
  "id_code" text,
  PRIMARY KEY (("email"))
) WITH comment = 'Student accounts (register.php). Students log in with their email and password.';

-- site_exams
CREATE TABLE IF NOT EXISTS "site_exams" (
  "id" int,
  "title" text,
  "subject" text,
  "class_level" text,
  "chapter" text,
  "description" text,
  "duration_minutes" int,
  "pass_percent" int,
  "attempts_allowed" int,
  "questions_per_attempt" int,
  "shuffle_questions" smallint,
  "shuffle_options" smallint,
  "negative_marks" decimal,
  "show_answers" smallint,
  "published" smallint,
  "created_at" timestamp,
  "lock_screen" smallint,
  "lock_limit" int,
  "group_ids" text,
  "board" text,
  "fee_paise" int,
  "one_by_one" smallint,
  "owner" text,
  PRIMARY KEY (("id"))
) WITH comment = 'Exams written in Admin → Exams.';

-- site_questions
CREATE TABLE IF NOT EXISTS "site_questions" (
  "exam_id" int,
  "id" text,
  "sort_order" int,
  "question_type" text,
  "question" text,
  "options" text,
  "answer" text,
  "explanation" text,
  "marks" int,
  "page" text,
  "level" text,
  "topic" text,
  PRIMARY KEY (("exam_id"), "id")
) WITH comment = 'The questions of each exam.';

-- site_attempts
CREATE TABLE IF NOT EXISTS "site_attempts" (
  "id" text,
  "exam_id" int,
  "exam_title" text,
  "email" text,
  "name" text,
  "status" text,
  "started" bigint,
  "deadline" bigint,
  "submitted" bigint,
  "negative_marks" decimal,
  "pass_percent" int,
  "show_answers" smallint,
  "questions" text,
  "answers" text,
  "score" decimal,
  "total_marks" int,
  "correct" int,
  "wrong" int,
  "unanswered" int,
  "percentage" decimal,
  "passed" smallint,
  "note" text,
  "lock_screen" smallint,
  "lock_limit" int,
  "leaves" int,
  "lock_state" text,
  "one_by_one" smallint,
  "position" int,
  "try_number" int,
  "order_id" text,
  "q_times" text,
  PRIMARY KEY (("id"))
) WITH comment = 'Every exam a student started or finished, with the questions they got and their answers.';
CREATE CUSTOM INDEX IF NOT EXISTS site_attempts_email_sai ON "site_attempts" ("email") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS site_attempts_status_sai ON "site_attempts" ("status") USING 'StorageAttachedIndex';

-- site_messages
CREATE TABLE IF NOT EXISTS "site_messages" (
  "id" text,
  "seq" bigint,
  "created_at" timestamp,
  "name" text,
  "email" text,
  "phone" text,
  "topic" text,
  "message" text,
  "answered_at" timestamp,
  PRIMARY KEY (("id"))
) WITH comment = 'Messages sent with the contact page form.';
CREATE CUSTOM INDEX IF NOT EXISTS site_messages_seq_sai ON "site_messages" ("seq") USING 'StorageAttachedIndex';

-- site_registrations
CREATE TABLE IF NOT EXISTS "site_registrations" (
  "id" text,
  "seq" bigint,
  "created_at" timestamp,
  "first_name" text,
  "last_name" text,
  "email" text,
  "phone" text,
  "learner_type" text,
  "board" text,
  "class_level" text,
  "institution" text,
  "guardian_email" text,
  PRIMARY KEY (("id"))
) WITH comment = 'Every registration form sent (a copy, kept even if the account is removed).';
CREATE CUSTOM INDEX IF NOT EXISTS site_registrations_email_sai ON "site_registrations" ("email") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS site_registrations_seq_sai ON "site_registrations" ("seq") USING 'StorageAttachedIndex';

-- site_certificates
CREATE TABLE IF NOT EXISTS "site_certificates" (
  "code" text,
  "email" text,
  "name" text,
  "title" text,
  "line" text,
  "course" text,
  "score" text,
  "issued_on" text,
  "design" text,
  "signer" text,
  "signer_role" text,
  "attempt_id" text,
  "exam_id" int,
  "revoked_at" timestamp,
  "created_at" timestamp,
  "class_level" text,
  "subject" text,
  "chapter" text,
  "marks" text,
  "percent" text,
  "message" text,
  "ai_name" text,
  "owner" text,
  PRIMARY KEY (("code"))
) WITH comment = 'Certificates (Admin → Certificates). Anyone can check one at certificate.php with its code.';
CREATE CUSTOM INDEX IF NOT EXISTS site_certificates_email_sai ON "site_certificates" ("email") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS site_certificates_attempt_id_sai ON "site_certificates" ("attempt_id") USING 'StorageAttachedIndex';

-- site_replies
CREATE TABLE IF NOT EXISTS "site_replies" (
  "id" text,
  "message_id" text,
  "created_at" timestamp,
  "status" text,
  "source" text,
  "ai_name" text,
  "category" text,
  "need" text,
  "needs_human" smallint,
  "subject" text,
  "body" text,
  "error" text,
  "sent_at" timestamp,
  PRIMARY KEY (("id"))
) WITH comment = 'Replies to contact messages: the AI''s drafts and the emails sent.';
CREATE CUSTOM INDEX IF NOT EXISTS site_replies_message_id_sai ON "site_replies" ("message_id") USING 'StorageAttachedIndex';

-- site_products
CREATE TABLE IF NOT EXISTS "site_products" (
  "id" text,
  "kind" text,
  "title" text,
  "description" text,
  "class_level" text,
  "subject" text,
  "price_paise" int,
  "file_name" text,
  "file_path" text,
  "file_size" bigint,
  "pages" text,
  "published" smallint,
  "cover" text,
  "duration_minutes" int,
  "sort_order" int,
  "created_at" timestamp,
  "updated_at" timestamp,
  PRIMARY KEY (("id"))
) WITH comment = 'Shop items: e-books, notes, question banks and video courses (Admin → Shop, Admin → Video courses).';

-- site_orders
CREATE TABLE IF NOT EXISTS "site_orders" (
  "id" text,
  "product_id" text,
  "product_title" text,
  "email" text,
  "name" text,
  "amount_paise" int,
  "status" text,
  "utr" text,
  "paid_from" text,
  "screenshot" text,
  "submitted_at" timestamp,
  "ai_verdict" text,
  "ai_notes" text,
  "ai_name" text,
  "admin_note" text,
  "decided_at" timestamp,
  "downloads" int,
  "created_at" timestamp,
  "admin_mail" text,
  "shot_hash" text,
  "decided_by" text,
  "ai_checks" text,
  "pay_method" text,
  "gw_link" text,
  "gw_url" text,
  "gw_until" bigint,
  "gw_payment" text,
  "refunded_paise" int,
  "reminded" smallint,
  "gw_via" text,
  PRIMARY KEY (("id"))
) WITH comment = 'Shop orders and exam fees. The download or exam opens only when the payment is approved (by the admin, by the AI when every check passed, from the wallet, or online when Razorpay or PhonePe confirms it).';
CREATE CUSTOM INDEX IF NOT EXISTS site_orders_email_sai ON "site_orders" ("email") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS site_orders_utr_sai ON "site_orders" ("utr") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS site_orders_status_sai ON "site_orders" ("status") USING 'StorageAttachedIndex';

-- site_wallets
CREATE TABLE IF NOT EXISTS "site_wallets" (
  "email" text,
  "balance_paise" bigint,
  "updated_at" timestamp,
  PRIMARY KEY (("email"))
) WITH comment = 'The wallet (Admin → Wallet): what each student has in it.';

-- site_wallet_tx
CREATE TABLE IF NOT EXISTS "site_wallet_tx" (
  "id" text,
  "email" text,
  "amount_paise" bigint,
  "balance_paise" bigint,
  "kind" text,
  "ref" text,
  "note" text,
  "created_by" text,
  "created_at" timestamp,
  PRIMARY KEY (("id"))
) WITH comment = 'Every change to a wallet: money added, spent, given back or changed by the admin.';
CREATE CUSTOM INDEX IF NOT EXISTS site_wallet_tx_email_sai ON "site_wallet_tx" ("email") USING 'StorageAttachedIndex';

-- site_refunds
CREATE TABLE IF NOT EXISTS "site_refunds" (
  "id" text,
  "order_id" text,
  "email" text,
  "amount_paise" int,
  "reason" text,
  "message" text,
  "status" text,
  "refund_to" text,
  "gw_via" text,
  "gw_refund" text,
  "gw_state" text,
  "note" text,
  "auto" smallint,
  "created_at" timestamp,
  "decided_at" timestamp,
  "decided_by" text,
  "checked_at" timestamp,
  PRIMARY KEY (("id"))
) WITH comment = 'Money given back for an order (Shop → Refunds & returns), asked for by the student or done by the admin or by itself.';
CREATE CUSTOM INDEX IF NOT EXISTS site_refunds_order_id_sai ON "site_refunds" ("order_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS site_refunds_status_sai ON "site_refunds" ("status") USING 'StorageAttachedIndex';

-- site_slides
CREATE TABLE IF NOT EXISTS "site_slides" (
  "id" text,
  "kind" text,
  "category" text,
  "title" text,
  "body" text,
  "link" text,
  "button" text,
  "icon" text,
  "image" text,
  "sort_order" int,
  "published" smallint,
  "created_at" timestamp,
  PRIMARY KEY (("id"))
) WITH comment = 'The home page''s sliders (Admin → Settings → Home page sliders).';
CREATE CUSTOM INDEX IF NOT EXISTS site_slides_kind_sai ON "site_slides" ("kind") USING 'StorageAttachedIndex';

-- site_chats
CREATE TABLE IF NOT EXISTS "site_chats" (
  "id" text,
  "created_at" timestamp,
  "updated_at" timestamp,
  "page" text,
  "turns" text,
  "asked" int,
  "name" text,
  "email" text,
  "phone" text,
  "message_id" text,
  "ai_name" text,
  PRIMARY KEY (("id"))
) WITH comment = 'The "Ask us" chat on the website (chat.php; Admin → AI Assistant → Website chat).';
CREATE CUSTOM INDEX IF NOT EXISTS site_chats_updated_at_sai ON "site_chats" ("updated_at") USING 'StorageAttachedIndex';

-- site_auto_log
CREATE TABLE IF NOT EXISTS "site_auto_log" (
  "id" text,
  "created_at" timestamp,
  "job" text,
  "status" text,
  "title" text,
  "detail" text,
  "ai_name" text,
  PRIMARY KEY (("id"))
) WITH comment = 'What the AI automation did by itself (Admin → AI Automation → Activity).';
CREATE CUSTOM INDEX IF NOT EXISTS site_auto_log_created_at_sai ON "site_auto_log" ("created_at") USING 'StorageAttachedIndex';

-- site_feedback
CREATE TABLE IF NOT EXISTS "site_feedback" (
  "attempt_id" text,
  "email" text,
  "body" text,
  "ai_name" text,
  "emailed" smallint,
  "created_at" timestamp,
  PRIMARY KEY (("attempt_id"))
) WITH comment = 'The AI''s feedback for a student on a finished exam (shown with the result).';
CREATE CUSTOM INDEX IF NOT EXISTS site_feedback_email_sai ON "site_feedback" ("email") USING 'StorageAttachedIndex';

-- site_signins
CREATE TABLE IF NOT EXISTS "site_signins" (
  "id" text,
  "created_at" timestamp,
  "who" text,
  "event" text,
  "ok" smallint,
  "ip" text,
  "agent" text,
  "detail" text,
  PRIMARY KEY (("id"))
) WITH comment = 'The admin''s sign-in history: passwords, emailed codes, trusted browsers and security changes (Settings → Security).';
CREATE CUSTOM INDEX IF NOT EXISTS site_signins_who_sai ON "site_signins" ("who") USING 'StorageAttachedIndex';

-- site_trusted
CREATE TABLE IF NOT EXISTS "site_trusted" (
  "id" text,
  "token_hash" text,
  "who" text,
  "pw_tag" text,
  "created_at" timestamp,
  "expires_at" timestamp,
  "last_used" timestamp,
  "ip" text,
  "agent" text,
  PRIMARY KEY (("id"))
) WITH comment = 'Browsers an admin trusted for 30 days after typing the emailed code.';
CREATE CUSTOM INDEX IF NOT EXISTS site_trusted_who_sai ON "site_trusted" ("who") USING 'StorageAttachedIndex';

-- site_payment_claims
CREATE TABLE IF NOT EXISTS "site_payment_claims" (
  "claim" text,
  "order_id" text,
  "created_at" timestamp,
  PRIMARY KEY (("claim"))
) WITH comment = 'UTRs and screenshots that paid for an order: each can pay for one order only.';

-- site_school_items
CREATE TABLE IF NOT EXISTS "site_school_items" (
  "kind" text,
  "name" text,
  "sort_order" int,
  PRIMARY KEY (("kind"), "name")
) WITH comment = 'The lists in Admin → School: classes, sections and subjects.';

-- site_groups
CREATE TABLE IF NOT EXISTS "site_groups" (
  "id" int,
  "name" text,
  "note" text,
  "created_at" timestamp,
  PRIMARY KEY (("id"))
) WITH comment = 'Student groups (Admin → School → Groups); an exam can be given to some groups only.';

-- site_group_members
CREATE TABLE IF NOT EXISTS "site_group_members" (
  "group_id" int,
  "email" text,
  PRIMARY KEY (("group_id"), "email")
) WITH comment = 'Who is in each group.';
CREATE CUSTOM INDEX IF NOT EXISTS site_group_members_email_sai ON "site_group_members" ("email") USING 'StorageAttachedIndex';

-- site_staff
CREATE TABLE IF NOT EXISTS "site_staff" (
  "email" text,
  "name" text,
  "phone" text,
  "subject" text,
  "role" text,
  "permissions" text,
  "password_hash" text,
  "active" smallint,
  "created_at" timestamp,
  "last_login" timestamp,
  "reset_hash" text,
  "reset_until" bigint,
  "vault_hash" text,
  "payout_upi" text,
  "payout_name" text,
  "payout_account" text,
  "payout_ifsc" text,
  "payout_bank" text,
  PRIMARY KEY (("email"))
) WITH comment = 'System admins, teachers and office staff who sign in to the admin with their email, and the parts each may use.';

-- site_parents
CREATE TABLE IF NOT EXISTS "site_parents" (
  "email" text,
  "name" text,
  "phone" text,
  "password_hash" text,
  "active" smallint,
  "created_at" timestamp,
  "last_login" timestamp,
  "reset_hash" text,
  "reset_until" bigint,
  PRIMARY KEY (("email"))
) WITH comment = 'Parents who sign in to the parent portal (parent.php); their children give this email as the parent''s.';

-- site_library
CREATE TABLE IF NOT EXISTS "site_library" (
  "id" text,
  "kind" text,
  "title" text,
  "subject" text,
  "class_level" text,
  "description" text,
  "file_name" text,
  "file_path" text,
  "file_size" bigint,
  "uploaded_by" text,
  "downloads" int,
  "published" smallint,
  "created_at" timestamp,
  "owner" text,
  PRIMARY KEY (("id"))
) WITH comment = 'The study library (library.php): PDFs of books, notes and question banks the teachers upload.';

-- site_notices
CREATE TABLE IF NOT EXISTS "site_notices" (
  "id" text,
  "kind" text,
  "title" text,
  "body" text,
  "event_date" text,
  "event_time" text,
  "place" text,
  "audience" text,
  "pinned" smallint,
  "author" text,
  "created_at" timestamp,
  "owner" text,
  PRIMARY KEY (("id"))
) WITH comment = 'The notice board (notices.php): notices, events, holidays and exam dates.';

-- site_inbox
CREATE TABLE IF NOT EXISTS "site_inbox" (
  "id" text,
  "created_at" timestamp,
  "sender" text,
  "to_kind" text,
  "to_value" text,
  "subject" text,
  "body" text,
  "emailed" int,
  "owner" text,
  PRIMARY KEY (("id"))
) WITH comment = 'Messages from the teachers to students (My account → Messages, and by email).';

-- site_inbox_read
CREATE TABLE IF NOT EXISTS "site_inbox_read" (
  "message_id" text,
  "email" text,
  "read_at" timestamp,
  PRIMARY KEY (("message_id"), "email")
) WITH comment = 'Which student has opened which message.';

-- site_exam_share
CREATE TABLE IF NOT EXISTS "site_exam_share" (
  "exam_id" int,
  "locked" smallint,
  "code_hash" text,
  "updated_at" timestamp,
  "updated_by" text,
  PRIMARY KEY (("exam_id"))
) WITH comment = 'Exam sharing (Exam Vault): each exam''s share code and the admin''s lock.';

-- site_exam_access
CREATE TABLE IF NOT EXISTS "site_exam_access" (
  "exam_id" int,
  "email" text,
  "status" text,
  "how" text,
  "note" text,
  "asked_at" timestamp,
  "decided_at" timestamp,
  "decided_by" text,
  PRIMARY KEY (("exam_id"), "email")
) WITH comment = 'Which teacher asked for, or may read, another person''s exam (Exam Vault → Shared exams).';
CREATE CUSTOM INDEX IF NOT EXISTS site_exam_access_email_sai ON "site_exam_access" ("email") USING 'StorageAttachedIndex';

-- site_earnings
CREATE TABLE IF NOT EXISTS "site_earnings" (
  "order_id" text,
  "kind" text,
  "email" text,
  "exam_id" int,
  "student" text,
  "student_name" text,
  "paid_paise" int,
  "percent" int,
  "share_paise" int,
  "earned_at" timestamp,
  "created_at" timestamp,
  PRIMARY KEY (("order_id"), "kind")
) WITH comment = 'Teacher earnings: the teacher''s share of each paid exam fee (and the share taken back when a fee is given back).';
CREATE CUSTOM INDEX IF NOT EXISTS site_earnings_email_sai ON "site_earnings" ("email") USING 'StorageAttachedIndex';

-- site_payouts
CREATE TABLE IF NOT EXISTS "site_payouts" (
  "id" text,
  "email" text,
  "amount_paise" bigint,
  "method" text,
  "upi" text,
  "account_name" text,
  "account_number" text,
  "ifsc" text,
  "bank" text,
  "status" text,
  "note" text,
  "admin_note" text,
  "reference" text,
  "requested_at" timestamp,
  "decided_at" timestamp,
  "decided_by" text,
  "paid_at" timestamp,
  PRIMARY KEY (("id"))
) WITH comment = 'Payouts the teachers ask for from their earnings (Admin → Teacher earnings).';
CREATE CUSTOM INDEX IF NOT EXISTS site_payouts_email_sai ON "site_payouts" ("email") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS site_payouts_status_sai ON "site_payouts" ("status") USING 'StorageAttachedIndex';

-- tm_teacher_profiles
CREATE TABLE IF NOT EXISTS "tm_teacher_profiles" (
  "id" bigint,
  "external_user_id" text,
  "name" text,
  "email" text,
  "phone" text,
  "subject" text,
  "password_hash" text,
  "status" text,
  "approved_by" text,
  "approved_at" timestamp,
  "last_login_at" timestamp,
  "created_at" timestamp,
  "updated_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_teacher_profiles_email_sai ON "tm_teacher_profiles" ("email") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_teacher_profiles_external_user_id_sai ON "tm_teacher_profiles" ("external_user_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_teacher_profiles_status_sai ON "tm_teacher_profiles" ("status") USING 'StorageAttachedIndex';

-- tm_students
CREATE TABLE IF NOT EXISTS "tm_students" (
  "id" bigint,
  "external_user_id" text,
  "name" text,
  "email" text,
  "password_hash" text,
  "status" text,
  "registered_at" timestamp,
  "updated_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_students_email_sai ON "tm_students" ("email") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_students_external_user_id_sai ON "tm_students" ("external_user_id") USING 'StorageAttachedIndex';

-- tm_question_banks
CREATE TABLE IF NOT EXISTS "tm_question_banks" (
  "id" bigint,
  "teacher_id" bigint,
  "title" text,
  "subject" text,
  "class_level" text,
  "description" text,
  "status" text,
  "created_at" timestamp,
  "updated_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_question_banks_teacher_id_sai ON "tm_question_banks" ("teacher_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_question_banks_subject_sai ON "tm_question_banks" ("subject") USING 'StorageAttachedIndex';

-- tm_questions
CREATE TABLE IF NOT EXISTS "tm_questions" (
  "id" bigint,
  "bank_id" bigint,
  "teacher_id" bigint,
  "qtype" text,
  "question_text" text,
  "options_json" text,
  "correct_answer" text,
  "explanation" text,
  "marks" decimal,
  "difficulty" text,
  "status" text,
  "review_note" text,
  "reviewed_by" text,
  "reviewed_at" timestamp,
  "content_hash" text,
  "deleted_at" timestamp,
  "created_at" timestamp,
  "updated_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_questions_bank_id_sai ON "tm_questions" ("bank_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_questions_teacher_id_sai ON "tm_questions" ("teacher_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_questions_status_sai ON "tm_questions" ("status") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_questions_difficulty_sai ON "tm_questions" ("difficulty") USING 'StorageAttachedIndex';

-- tm_access_requests
CREATE TABLE IF NOT EXISTS "tm_access_requests" (
  "id" bigint,
  "bank_id" bigint,
  "requester_teacher_id" bigint,
  "owner_teacher_id" bigint,
  "want_view" smallint,
  "want_use" smallint,
  "want_edit" smallint,
  "want_download" smallint,
  "duration_days" bigint,
  "message" text,
  "status" text,
  "pending_guard" smallint,
  "decided_by_type" text,
  "decided_by" text,
  "decided_at" timestamp,
  "decision_note" text,
  "created_at" timestamp,
  "updated_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_access_requests_bank_id_sai ON "tm_access_requests" ("bank_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_access_requests_owner_teacher_id_sai ON "tm_access_requests" ("owner_teacher_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_access_requests_requester_teacher_id_sai ON "tm_access_requests" ("requester_teacher_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_access_requests_status_sai ON "tm_access_requests" ("status") USING 'StorageAttachedIndex';

-- tm_question_permissions
CREATE TABLE IF NOT EXISTS "tm_question_permissions" (
  "id" bigint,
  "bank_id" bigint,
  "grantee_teacher_id" bigint,
  "can_view" smallint,
  "can_use_in_exam" smallint,
  "can_edit" smallint,
  "can_download" smallint,
  "granted_by_type" text,
  "granted_by" text,
  "request_id" bigint,
  "starts_at" timestamp,
  "expires_at" timestamp,
  "revoked_at" timestamp,
  "revoked_by" text,
  "revoke_reason" text,
  "created_at" timestamp,
  "updated_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_question_permissions_bank_id_sai ON "tm_question_permissions" ("bank_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_question_permissions_grantee_teacher_id_sai ON "tm_question_permissions" ("grantee_teacher_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_question_permissions_expires_at_sai ON "tm_question_permissions" ("expires_at") USING 'StorageAttachedIndex';

-- tm_question_locks
CREATE TABLE IF NOT EXISTS "tm_question_locks" (
  "id" bigint,
  "target_type" text,
  "target_id" bigint,
  "reason" text,
  "locked_by" text,
  "locked_at" timestamp,
  "unlocked_by" text,
  "unlocked_at" timestamp,
  "active_guard" smallint,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_question_locks_target_type_sai ON "tm_question_locks" ("target_type") USING 'StorageAttachedIndex';

-- tm_teacher_exams
CREATE TABLE IF NOT EXISTS "tm_teacher_exams" (
  "id" bigint,
  "teacher_id" bigint,
  "title" text,
  "description" text,
  "subject" text,
  "class_level" text,
  "price_paise" bigint,
  "duration_minutes" bigint,
  "visibility" text,
  "status" text,
  "review_note" text,
  "reviewed_by" text,
  "reviewed_at" timestamp,
  "deleted_at" timestamp,
  "created_at" timestamp,
  "updated_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_teacher_exams_teacher_id_sai ON "tm_teacher_exams" ("teacher_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_teacher_exams_status_sai ON "tm_teacher_exams" ("status") USING 'StorageAttachedIndex';

-- tm_exam_questions
CREATE TABLE IF NOT EXISTS "tm_exam_questions" (
  "exam_id" bigint,
  "question_id" bigint,
  "position" bigint,
  "added_at" timestamp,
  PRIMARY KEY (("exam_id"), "question_id")
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_exam_questions_question_id_sai ON "tm_exam_questions" ("question_id") USING 'StorageAttachedIndex';

-- tm_exam_payments
CREATE TABLE IF NOT EXISTS "tm_exam_payments" (
  "id" bigint,
  "exam_id" bigint,
  "student_id" bigint,
  "teacher_id" bigint,
  "amount_paise" bigint,
  "currency" text,
  "provider" text,
  "provider_order_id" text,
  "provider_payment_id" text,
  "utr" text,
  "status" text,
  "failure_reason" text,
  "verified_by" text,
  "verified_at" timestamp,
  "refunded_paise" bigint,
  "refunded_at" timestamp,
  "created_at" timestamp,
  "updated_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_exam_payments_provider_sai ON "tm_exam_payments" ("provider") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_exam_payments_utr_sai ON "tm_exam_payments" ("utr") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_exam_payments_exam_id_sai ON "tm_exam_payments" ("exam_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_exam_payments_teacher_id_sai ON "tm_exam_payments" ("teacher_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_exam_payments_status_sai ON "tm_exam_payments" ("status") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_exam_payments_student_id_sai ON "tm_exam_payments" ("student_id") USING 'StorageAttachedIndex';

-- tm_exam_attempts
CREATE TABLE IF NOT EXISTS "tm_exam_attempts" (
  "id" bigint,
  "exam_id" bigint,
  "student_id" bigint,
  "payment_id" bigint,
  "question_ids_json" text,
  "answers_json" text,
  "score" decimal,
  "total" decimal,
  "started_at" timestamp,
  "submitted_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_exam_attempts_exam_id_sai ON "tm_exam_attempts" ("exam_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_exam_attempts_student_id_sai ON "tm_exam_attempts" ("student_id") USING 'StorageAttachedIndex';

-- tm_commission_settings
CREATE TABLE IF NOT EXISTS "tm_commission_settings" (
  "id" bigint,
  "scope" text,
  "scope_id" bigint,
  "teacher_bp" bigint,
  "default_price_paise" bigint,
  "min_withdrawal_paise" bigint,
  "is_current" smallint,
  "note" text,
  "created_by" text,
  "created_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_commission_settings_scope_sai ON "tm_commission_settings" ("scope") USING 'StorageAttachedIndex';

-- tm_teacher_commissions
CREATE TABLE IF NOT EXISTS "tm_teacher_commissions" (
  "id" bigint,
  "payment_id" bigint,
  "teacher_id" bigint,
  "exam_id" bigint,
  "kind" text,
  "gross_paise" int,
  "teacher_bp" bigint,
  "teacher_paise" int,
  "platform_paise" int,
  "wallet_txn_id" bigint,
  "created_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_teacher_commissions_payment_id_sai ON "tm_teacher_commissions" ("payment_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_teacher_commissions_teacher_id_sai ON "tm_teacher_commissions" ("teacher_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_teacher_commissions_exam_id_sai ON "tm_teacher_commissions" ("exam_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_teacher_commissions_created_at_sai ON "tm_teacher_commissions" ("created_at") USING 'StorageAttachedIndex';

-- tm_wallets
CREATE TABLE IF NOT EXISTS "tm_wallets" (
  "id" bigint,
  "teacher_id" bigint,
  "balance_paise" bigint,
  "reserved_paise" bigint,
  "total_earned_paise" bigint,
  "total_withdrawn_paise" bigint,
  "total_adjusted_paise" bigint,
  "version" bigint,
  "created_at" timestamp,
  "updated_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_wallets_teacher_id_sai ON "tm_wallets" ("teacher_id") USING 'StorageAttachedIndex';

-- tm_wallet_transactions
CREATE TABLE IF NOT EXISTS "tm_wallet_transactions" (
  "id" bigint,
  "wallet_id" bigint,
  "teacher_id" bigint,
  "txn_type" text,
  "balance_change" bigint,
  "reserved_change" bigint,
  "balance_after" bigint,
  "reserved_after" bigint,
  "reference_type" text,
  "reference_id" bigint,
  "idempotency_key" text,
  "description" text,
  "created_by" text,
  "created_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_wallet_transactions_idempotency_key_sai ON "tm_wallet_transactions" ("idempotency_key") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_wallet_transactions_wallet_id_sai ON "tm_wallet_transactions" ("wallet_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_wallet_transactions_reference_type_sai ON "tm_wallet_transactions" ("reference_type") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_wallet_transactions_teacher_id_sai ON "tm_wallet_transactions" ("teacher_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_wallet_transactions_txn_type_sai ON "tm_wallet_transactions" ("txn_type") USING 'StorageAttachedIndex';

-- tm_wallet_ledger
CREATE TABLE IF NOT EXISTS "tm_wallet_ledger" (
  "id" bigint,
  "txn_id" bigint,
  "account" text,
  "teacher_id" bigint,
  "direction" text,
  "amount_paise" bigint,
  "created_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_wallet_ledger_txn_id_sai ON "tm_wallet_ledger" ("txn_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_wallet_ledger_account_sai ON "tm_wallet_ledger" ("account") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_wallet_ledger_teacher_id_sai ON "tm_wallet_ledger" ("teacher_id") USING 'StorageAttachedIndex';

-- tm_payout_accounts
CREATE TABLE IF NOT EXISTS "tm_payout_accounts" (
  "id" bigint,
  "teacher_id" bigint,
  "method" text,
  "label" text,
  "upi_id" text,
  "account_holder" text,
  "account_number_enc" text,
  "account_last4" text,
  "ifsc" text,
  "bank_name" text,
  "is_default" smallint,
  "status" text,
  "provider_fund_account_id" text,
  "created_at" timestamp,
  "updated_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_payout_accounts_teacher_id_sai ON "tm_payout_accounts" ("teacher_id") USING 'StorageAttachedIndex';

-- tm_withdrawal_requests
CREATE TABLE IF NOT EXISTS "tm_withdrawal_requests" (
  "id" bigint,
  "teacher_id" bigint,
  "wallet_id" bigint,
  "payout_account_id" bigint,
  "amount_paise" bigint,
  "method" text,
  "account_snapshot" text,
  "status" text,
  "teacher_note" text,
  "admin_note" text,
  "decided_by" text,
  "decided_at" timestamp,
  "reference_id" text,
  "paid_at" timestamp,
  "idempotency_key" text,
  "created_at" timestamp,
  "updated_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_withdrawal_requests_idempotency_key_sai ON "tm_withdrawal_requests" ("idempotency_key") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_withdrawal_requests_teacher_id_sai ON "tm_withdrawal_requests" ("teacher_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_withdrawal_requests_status_sai ON "tm_withdrawal_requests" ("status") USING 'StorageAttachedIndex';

-- tm_payout_transactions
CREATE TABLE IF NOT EXISTS "tm_payout_transactions" (
  "id" bigint,
  "withdrawal_id" bigint,
  "provider" text,
  "provider_payout_id" text,
  "amount_paise" bigint,
  "status" text,
  "reference_id" text,
  "operator" text,
  "confirmed_by" text,
  "failure_reason" text,
  "response_excerpt" text,
  "created_at" timestamp,
  "updated_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_payout_transactions_provider_sai ON "tm_payout_transactions" ("provider") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_payout_transactions_withdrawal_id_sai ON "tm_payout_transactions" ("withdrawal_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_payout_transactions_status_sai ON "tm_payout_transactions" ("status") USING 'StorageAttachedIndex';

-- tm_admin_audit_logs
CREATE TABLE IF NOT EXISTS "tm_admin_audit_logs" (
  "id" bigint,
  "actor_type" text,
  "actor_id" text,
  "action" text,
  "target_type" text,
  "target_id" text,
  "details" text,
  "ip" text,
  "user_agent" text,
  "prev_hash" text,
  "entry_hash" text,
  "created_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_admin_audit_logs_action_sai ON "tm_admin_audit_logs" ("action") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_admin_audit_logs_target_type_sai ON "tm_admin_audit_logs" ("target_type") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_admin_audit_logs_actor_type_sai ON "tm_admin_audit_logs" ("actor_type") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_admin_audit_logs_created_at_sai ON "tm_admin_audit_logs" ("created_at") USING 'StorageAttachedIndex';

-- tm_notifications
CREATE TABLE IF NOT EXISTS "tm_notifications" (
  "id" bigint,
  "recipient_type" text,
  "recipient_id" bigint,
  "title" text,
  "body" text,
  "link" text,
  "read_at" timestamp,
  "created_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_notifications_recipient_type_sai ON "tm_notifications" ("recipient_type") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS tm_notifications_created_at_sai ON "tm_notifications" ("created_at") USING 'StorageAttachedIndex';

-- tm_webhook_events
CREATE TABLE IF NOT EXISTS "tm_webhook_events" (
  "id" bigint,
  "provider" text,
  "event_id" text,
  "event_type" text,
  "payload_sha256" text,
  "status" text,
  "error" text,
  "received_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_webhook_events_provider_sai ON "tm_webhook_events" ("provider") USING 'StorageAttachedIndex';

-- tm_rate_limits
CREATE TABLE IF NOT EXISTS "tm_rate_limits" (
  "bucket" text,
  "window_start" bigint,
  "hits" bigint,
  PRIMARY KEY (("bucket"), "window_start")
);
CREATE CUSTOM INDEX IF NOT EXISTS tm_rate_limits_window_start_sai ON "tm_rate_limits" ("window_start") USING 'StorageAttachedIndex';

-- teacher_payment_details
CREATE TABLE IF NOT EXISTS "teacher_payment_details" (
  "id" bigint,
  "teacher_id" text,
  "upi_id" text,
  "upi_mobile" text,
  "qr_file" text,
  "qr_mime" text,
  "account_holder" text,
  "account_number" text,
  "ifsc" text,
  "bank_name" text,
  "is_current" smallint,
  "created_by" text,
  "created_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS teacher_payment_details_teacher_id_sai ON "teacher_payment_details" ("teacher_id") USING 'StorageAttachedIndex';

-- teacher_withdrawal_requests
CREATE TABLE IF NOT EXISTS "teacher_withdrawal_requests" (
  "id" bigint,
  "teacher_id" text,
  "teacher_name" text,
  "amount_paise" bigint,
  "method" text,
  "details_id" bigint,
  "teacher_note" text,
  "status" text,
  "reserve_state" text,
  "wallet_ref" text,
  "active_key" text,
  "admin_remark" text,
  "decided_by" text,
  "decided_at" timestamp,
  "paid_at" timestamp,
  "created_at" timestamp,
  "updated_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS teacher_withdrawal_requests_wallet_ref_sai ON "teacher_withdrawal_requests" ("wallet_ref") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS teacher_withdrawal_requests_active_key_sai ON "teacher_withdrawal_requests" ("active_key") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS teacher_withdrawal_requests_teacher_id_sai ON "teacher_withdrawal_requests" ("teacher_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS teacher_withdrawal_requests_status_sai ON "teacher_withdrawal_requests" ("status") USING 'StorageAttachedIndex';

-- teacher_withdrawal_history
CREATE TABLE IF NOT EXISTS "teacher_withdrawal_history" (
  "id" bigint,
  "request_id" bigint,
  "teacher_id" text,
  "actor" text,
  "actor_role" text,
  "action" text,
  "from_status" text,
  "to_status" text,
  "note" text,
  "notified" smallint,
  "ip" text,
  "created_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS teacher_withdrawal_history_request_id_sai ON "teacher_withdrawal_history" ("request_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS teacher_withdrawal_history_teacher_id_sai ON "teacher_withdrawal_history" ("teacher_id") USING 'StorageAttachedIndex';

-- teacher_payment_receipts
CREATE TABLE IF NOT EXISTS "teacher_payment_receipts" (
  "id" bigint,
  "request_id" bigint,
  "teacher_id" text,
  "reference" text,
  "reference_key" text,
  "amount_paise" bigint,
  "method" text,
  "paid_on" date,
  "receipt_file" text,
  "receipt_mime" text,
  "admin_id" text,
  "created_at" timestamp,
  PRIMARY KEY (("id"))
);
CREATE CUSTOM INDEX IF NOT EXISTS teacher_payment_receipts_request_id_sai ON "teacher_payment_receipts" ("request_id") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS teacher_payment_receipts_reference_key_sai ON "teacher_payment_receipts" ("reference_key") USING 'StorageAttachedIndex';
CREATE CUSTOM INDEX IF NOT EXISTS teacher_payment_receipts_teacher_id_sai ON "teacher_payment_receipts" ("teacher_id") USING 'StorageAttachedIndex';

-- End of file (tables only).
