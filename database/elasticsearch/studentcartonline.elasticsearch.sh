#!/usr/bin/env bash
# ==============================================================================================================
# Student Cart Online (studentcartonline.in): the database for Elasticsearch, schema version 21, tables only (no data).
# Made by html_site/db-copies.php (php deploy/make_all_databases.php writes it again after a change of the tables).
# ==============================================================================================================
# HOW TO USE IT
#  1. Elasticsearch 8 (Elastic Cloud, or your own server), and bash with curl (Linux, Mac, or Git Bash on Windows).
#  2. ES_URL=https://your-server:9200 ES_API_KEY=your-api-key bash this file
#     (or ES_USER=elastic ES_PASSWORD=… instead of the key; own computer without security: bash this file).
#     It makes one index per table, named studentcartonline_<table>, with a mapping for every column, and loads the rows.
#  3. Kibana → Discover → a data view for "studentcartonline_*". Run it again at any time: documents are replaced.
#     Passwords, codes and bank account numbers are never put in (see "left_out" in each index's _meta).
#
# TABLES
#  The website (html_site/site-db.php):
#    site_meta                    The database's own notes: its version (schema), when it was made, the next ex…
#    site_students                Student accounts (register.php). Students log in with their email and passwor…
#    site_exams                   Exams written in Admin → Exams.
#    site_questions               The questions of each exam.
#    site_attempts                Every exam a student started or finished, with the questions they got and the…
#    site_messages                Messages sent with the contact page form.
#    site_registrations           Every registration form sent (a copy, kept even if the account is removed).
#    site_certificates            Certificates (Admin → Certificates). Anyone can check one at certificate.php …
#    site_replies                 Replies to contact messages: the AI's drafts and the emails sent.
#    site_products                Shop items: e-books, notes, question banks and video courses (Admin → Shop, A…
#    site_orders                  Shop orders and exam fees. The download or exam opens only when the payment i…
#    site_wallets                 The wallet (Admin → Wallet): what each student has in it.
#    site_wallet_tx               Every change to a wallet: money added, spent, given back or changed by the ad…
#    site_refunds                 Money given back for an order (Shop → Refunds & returns), asked for by the st…
#    site_slides                  The home page's sliders (Admin → Settings → Home page sliders).
#    site_chats                   The "Ask us" chat on the website (chat.php; Admin → AI Assistant → Website ch…
#    site_auto_log                What the AI automation did by itself (Admin → AI Automation → Activity).
#    site_feedback                The AI's feedback for a student on a finished exam (shown with the result).
#    site_signins                 The admin's sign-in history: passwords, emailed codes, trusted browsers and s…
#    site_trusted                 Browsers an admin trusted for 30 days after typing the emailed code.
#    site_payment_claims          UTRs and screenshots that paid for an order: each can pay for one order only.
#    site_school_items            The lists in Admin → School: classes, sections and subjects.
#    site_groups                  Student groups (Admin → School → Groups); an exam can be given to some groups…
#    site_group_members           Who is in each group.
#    site_staff                   System admins, teachers and office staff who sign in to the admin with their …
#    site_parents                 Parents who sign in to the parent portal (parent.php); their children give th…
#    site_library                 The study library (library.php): PDFs of books, notes and question banks the …
#    site_notices                 The notice board (notices.php): notices, events, holidays and exam dates.
#    site_inbox                   Messages from the teachers to students (My account → Messages, and by email).
#    site_inbox_read              Which student has opened which message.
#    site_exam_share              Exam sharing (Exam Vault): each exam's share code and the admin's lock.
#    site_exam_access             Which teacher asked for, or may read, another person's exam (Exam Vault → Sha…
#    site_earnings                Teacher earnings: the teacher's share of each paid exam fee (and the share ta…
#    site_payouts                 Payouts the teachers ask for from their earnings (Admin → Teacher earnings).
#  Teacher Enterprise (teacher_enterprise_module): tables starting with tm_:
#    tm_teacher_profiles
#    tm_students
#    tm_question_banks
#    tm_questions
#    tm_access_requests
#    tm_question_permissions
#    tm_question_locks
#    tm_teacher_exams
#    tm_exam_questions
#    tm_exam_payments
#    tm_exam_attempts
#    tm_commission_settings
#    tm_teacher_commissions
#    tm_wallets
#    tm_wallet_transactions
#    tm_wallet_ledger
#    tm_payout_accounts
#    tm_withdrawal_requests
#    tm_payout_transactions
#    tm_admin_audit_logs
#    tm_notifications
#    tm_webhook_events
#    tm_rate_limits
#  Withdrawal approvals (html_site/teacher_withdrawal_system.php):
#    teacher_payment_details
#    teacher_withdrawal_requests
#    teacher_withdrawal_history
#    teacher_payment_receipts
# ==============================================================================================================

set -u
ES_URL="${ES_URL:-http://localhost:9200}"
ES_URL="${ES_URL%/}"
CURL=(curl -sS)
if [ -n "${ES_API_KEY:-}" ]; then CURL+=(-H "Authorization: ApiKey $ES_API_KEY"); fi
if [ -n "${ES_USER:-}" ]; then CURL+=(-u "$ES_USER:${ES_PASSWORD:-}"); fi
problems=0

# Makes the index $1 (once) from the settings and mappings given on stdin.
index() {
  local body code out
  body=$(cat)
  code=$("${CURL[@]}" -o /dev/null -w '%{http_code}' -I "$ES_URL/$1")
  if [ "$code" = "200" ]; then echo "$1: already there"; return; fi
  out=$(printf '%s' "$body" | "${CURL[@]}" -H 'Content-Type: application/json' -X PUT "$ES_URL/$1" --data-binary @-)
  case "$out" in *'"acknowledged":true'*) echo "$1: made" ;; *) echo "$1: PROBLEM $out"; problems=$((problems + 1)) ;; esac
}

# Sends the documents given on stdin (the _bulk format); one with the same _id is replaced.
bulk() {
  local out
  out=$("${CURL[@]}" -H 'Content-Type: application/x-ndjson' -X POST "$ES_URL/_bulk" --data-binary @-)
  case "$out" in *'"errors":false'*) ;; *) echo "PROBLEM in $1: ${out:0:600}"; problems=$((problems + 1)) ;; esac
}

index studentcartonline_site_meta <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_meta","part":"site","primary":["name"],"schema":"21","note":"The database's own notes: its version (schema), when it was made, the next exam number."},"properties":{"name":{"type":"keyword"},"value":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}}}}}
SCO_JSON

index studentcartonline_site_students <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_students","part":"site","primary":["email"],"schema":"21","note":"Student accounts (register.php). Students log in with their email and password.","left_out":["password_hash","reset_hash"]},"properties":{"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"first_name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"last_name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"phone":{"type":"keyword"},"learner_type":{"type":"keyword"},"board":{"type":"keyword"},"class_level":{"type":"keyword"},"institution":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"guardian_email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"reset_until":{"type":"long"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"section":{"type":"keyword"},"subject":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"chapter":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"id_code":{"type":"keyword"}}}}
SCO_JSON

index studentcartonline_site_exams <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_exams","part":"site","primary":["id"],"schema":"21","note":"Exams written in Admin → Exams."},"properties":{"id":{"type":"integer"},"title":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"subject":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"class_level":{"type":"keyword"},"chapter":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"description":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"duration_minutes":{"type":"integer"},"pass_percent":{"type":"integer"},"attempts_allowed":{"type":"integer"},"questions_per_attempt":{"type":"integer"},"shuffle_questions":{"type":"short"},"shuffle_options":{"type":"short"},"negative_marks":{"type":"scaled_float","scaling_factor":100},"show_answers":{"type":"short"},"published":{"type":"short"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"lock_screen":{"type":"short"},"lock_limit":{"type":"integer"},"group_ids":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"board":{"type":"keyword"},"fee_paise":{"type":"integer"},"one_by_one":{"type":"short"},"owner":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}}}}}
SCO_JSON

index studentcartonline_site_questions <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_questions","part":"site","primary":["exam_id","id"],"schema":"21","note":"The questions of each exam."},"properties":{"exam_id":{"type":"integer"},"id":{"type":"keyword"},"sort_order":{"type":"integer"},"question_type":{"type":"keyword"},"question":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"options":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"answer":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"explanation":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"marks":{"type":"integer"},"page":{"type":"keyword"},"level":{"type":"keyword"},"topic":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}}}}}
SCO_JSON

index studentcartonline_site_attempts <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_attempts","part":"site","primary":["id"],"schema":"21","note":"Every exam a student started or finished, with the questions they got and their answers."},"properties":{"id":{"type":"keyword"},"exam_id":{"type":"integer"},"exam_title":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"status":{"type":"keyword"},"started":{"type":"long"},"deadline":{"type":"long"},"submitted":{"type":"long"},"negative_marks":{"type":"scaled_float","scaling_factor":100},"pass_percent":{"type":"integer"},"show_answers":{"type":"short"},"questions":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"answers":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"score":{"type":"scaled_float","scaling_factor":100},"total_marks":{"type":"integer"},"correct":{"type":"integer"},"wrong":{"type":"integer"},"unanswered":{"type":"integer"},"percentage":{"type":"scaled_float","scaling_factor":10},"passed":{"type":"short"},"note":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"lock_screen":{"type":"short"},"lock_limit":{"type":"integer"},"leaves":{"type":"integer"},"lock_state":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"one_by_one":{"type":"short"},"position":{"type":"integer"},"try_number":{"type":"integer"},"order_id":{"type":"keyword"},"q_times":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}}}}}
SCO_JSON

index studentcartonline_site_messages <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_messages","part":"site","primary":["id"],"schema":"21","note":"Messages sent with the contact page form."},"properties":{"id":{"type":"keyword"},"seq":{"type":"long"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"phone":{"type":"keyword"},"topic":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"message":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"answered_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_site_registrations <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_registrations","part":"site","primary":["id"],"schema":"21","note":"Every registration form sent (a copy, kept even if the account is removed)."},"properties":{"id":{"type":"keyword"},"seq":{"type":"long"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"first_name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"last_name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"phone":{"type":"keyword"},"learner_type":{"type":"keyword"},"board":{"type":"keyword"},"class_level":{"type":"keyword"},"institution":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"guardian_email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}}}}}
SCO_JSON

index studentcartonline_site_certificates <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_certificates","part":"site","primary":["code"],"schema":"21","note":"Certificates (Admin → Certificates). Anyone can check one at certificate.php with its code."},"properties":{"code":{"type":"keyword"},"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"title":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"line":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"course":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"score":{"type":"keyword"},"issued_on":{"type":"keyword"},"design":{"type":"keyword"},"signer":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"signer_role":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"attempt_id":{"type":"keyword"},"exam_id":{"type":"integer"},"revoked_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"class_level":{"type":"keyword"},"subject":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"chapter":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"marks":{"type":"keyword"},"percent":{"type":"keyword"},"message":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"ai_name":{"type":"keyword"},"owner":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}}}}}
SCO_JSON

index studentcartonline_site_replies <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_replies","part":"site","primary":["id"],"schema":"21","note":"Replies to contact messages: the AI's drafts and the emails sent."},"properties":{"id":{"type":"keyword"},"message_id":{"type":"keyword"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"status":{"type":"keyword"},"source":{"type":"keyword"},"ai_name":{"type":"keyword"},"category":{"type":"keyword"},"need":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"needs_human":{"type":"short"},"subject":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"body":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"error":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"sent_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_site_products <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_products","part":"site","primary":["id"],"schema":"21","note":"Shop items: e-books, notes, question banks and video courses (Admin → Shop, Admin → Video courses)."},"properties":{"id":{"type":"keyword"},"kind":{"type":"keyword"},"title":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"description":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"class_level":{"type":"keyword"},"subject":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"price_paise":{"type":"integer"},"file_name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"file_path":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"file_size":{"type":"long"},"pages":{"type":"keyword"},"published":{"type":"short"},"cover":{"type":"keyword"},"duration_minutes":{"type":"integer"},"sort_order":{"type":"integer"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"updated_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_site_orders <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_orders","part":"site","primary":["id"],"schema":"21","note":"Shop orders and exam fees. The download or exam opens only when the payment is approved (by the admin, by the AI when every check passed, from the wallet, or online when Razorpay or PhonePe confirms it)."},"properties":{"id":{"type":"keyword"},"product_id":{"type":"keyword"},"product_title":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"amount_paise":{"type":"integer"},"status":{"type":"keyword"},"utr":{"type":"keyword"},"paid_from":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"screenshot":{"type":"keyword"},"submitted_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"ai_verdict":{"type":"keyword"},"ai_notes":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"ai_name":{"type":"keyword"},"admin_note":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"decided_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"downloads":{"type":"integer"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"admin_mail":{"type":"keyword"},"shot_hash":{"type":"keyword"},"decided_by":{"type":"keyword"},"ai_checks":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"pay_method":{"type":"keyword"},"gw_link":{"type":"keyword"},"gw_url":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"gw_until":{"type":"long"},"gw_payment":{"type":"keyword"},"refunded_paise":{"type":"integer"},"reminded":{"type":"short"},"gw_via":{"type":"keyword"}}}}
SCO_JSON

index studentcartonline_site_wallets <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_wallets","part":"site","primary":["email"],"schema":"21","note":"The wallet (Admin → Wallet): what each student has in it."},"properties":{"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"balance_paise":{"type":"long"},"updated_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_site_wallet_tx <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_wallet_tx","part":"site","primary":["id"],"schema":"21","note":"Every change to a wallet: money added, spent, given back or changed by the admin."},"properties":{"id":{"type":"keyword"},"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"amount_paise":{"type":"long"},"balance_paise":{"type":"long"},"kind":{"type":"keyword"},"ref":{"type":"keyword"},"note":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"created_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_site_refunds <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_refunds","part":"site","primary":["id"],"schema":"21","note":"Money given back for an order (Shop → Refunds & returns), asked for by the student or done by the admin or by itself."},"properties":{"id":{"type":"keyword"},"order_id":{"type":"keyword"},"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"amount_paise":{"type":"integer"},"reason":{"type":"keyword"},"message":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"status":{"type":"keyword"},"refund_to":{"type":"keyword"},"gw_via":{"type":"keyword"},"gw_refund":{"type":"keyword"},"gw_state":{"type":"keyword"},"note":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"auto":{"type":"short"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"decided_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"decided_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"checked_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_site_slides <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_slides","part":"site","primary":["id"],"schema":"21","note":"The home page's sliders (Admin → Settings → Home page sliders)."},"properties":{"id":{"type":"keyword"},"kind":{"type":"keyword"},"category":{"type":"keyword"},"title":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"body":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"link":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"button":{"type":"keyword"},"icon":{"type":"keyword"},"image":{"type":"keyword"},"sort_order":{"type":"integer"},"published":{"type":"short"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_site_chats <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_chats","part":"site","primary":["id"],"schema":"21","note":"The \"Ask us\" chat on the website (chat.php; Admin → AI Assistant → Website chat)."},"properties":{"id":{"type":"keyword"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"updated_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"page":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"turns":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"asked":{"type":"integer"},"name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"phone":{"type":"keyword"},"message_id":{"type":"keyword"},"ai_name":{"type":"keyword"}}}}
SCO_JSON

index studentcartonline_site_auto_log <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_auto_log","part":"site","primary":["id"],"schema":"21","note":"What the AI automation did by itself (Admin → AI Automation → Activity)."},"properties":{"id":{"type":"keyword"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"job":{"type":"keyword"},"status":{"type":"keyword"},"title":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"detail":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"ai_name":{"type":"keyword"}}}}
SCO_JSON

index studentcartonline_site_feedback <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_feedback","part":"site","primary":["attempt_id"],"schema":"21","note":"The AI's feedback for a student on a finished exam (shown with the result)."},"properties":{"attempt_id":{"type":"keyword"},"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"body":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"ai_name":{"type":"keyword"},"emailed":{"type":"short"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_site_signins <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_signins","part":"site","primary":["id"],"schema":"21","note":"The admin's sign-in history: passwords, emailed codes, trusted browsers and security changes (Settings → Security)."},"properties":{"id":{"type":"keyword"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"who":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"event":{"type":"keyword"},"ok":{"type":"short"},"ip":{"type":"keyword"},"agent":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"detail":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}}}}}
SCO_JSON

index studentcartonline_site_trusted <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_trusted","part":"site","primary":["id"],"schema":"21","note":"Browsers an admin trusted for 30 days after typing the emailed code.","left_out":["token_hash"]},"properties":{"id":{"type":"keyword"},"who":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"pw_tag":{"type":"keyword"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"expires_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"last_used":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"ip":{"type":"keyword"},"agent":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}}}}}
SCO_JSON

index studentcartonline_site_payment_claims <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_payment_claims","part":"site","primary":["claim"],"schema":"21","note":"UTRs and screenshots that paid for an order: each can pay for one order only."},"properties":{"claim":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"order_id":{"type":"keyword"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_site_school_items <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_school_items","part":"site","primary":["kind","name"],"schema":"21","note":"The lists in Admin → School: classes, sections and subjects."},"properties":{"kind":{"type":"keyword"},"name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"sort_order":{"type":"integer"}}}}
SCO_JSON

index studentcartonline_site_groups <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_groups","part":"site","primary":["id"],"schema":"21","note":"Student groups (Admin → School → Groups); an exam can be given to some groups only."},"properties":{"id":{"type":"integer"},"name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"note":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_site_group_members <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_group_members","part":"site","primary":["group_id","email"],"schema":"21","note":"Who is in each group."},"properties":{"group_id":{"type":"integer"},"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}}}}}
SCO_JSON

index studentcartonline_site_staff <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_staff","part":"site","primary":["email"],"schema":"21","note":"System admins, teachers and office staff who sign in to the admin with their email, and the parts each may use.","left_out":["password_hash","reset_hash","vault_hash"]},"properties":{"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"phone":{"type":"keyword"},"subject":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"role":{"type":"keyword"},"permissions":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"active":{"type":"short"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"last_login":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"reset_until":{"type":"long"},"payout_upi":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"payout_name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"payout_account":{"type":"keyword"},"payout_ifsc":{"type":"keyword"},"payout_bank":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}}}}}
SCO_JSON

index studentcartonline_site_parents <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_parents","part":"site","primary":["email"],"schema":"21","note":"Parents who sign in to the parent portal (parent.php); their children give this email as the parent's.","left_out":["password_hash","reset_hash"]},"properties":{"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"phone":{"type":"keyword"},"active":{"type":"short"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"last_login":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"reset_until":{"type":"long"}}}}
SCO_JSON

index studentcartonline_site_library <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_library","part":"site","primary":["id"],"schema":"21","note":"The study library (library.php): PDFs of books, notes and question banks the teachers upload."},"properties":{"id":{"type":"keyword"},"kind":{"type":"keyword"},"title":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"subject":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"class_level":{"type":"keyword"},"description":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"file_name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"file_path":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"file_size":{"type":"long"},"uploaded_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"downloads":{"type":"integer"},"published":{"type":"short"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"owner":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}}}}}
SCO_JSON

index studentcartonline_site_notices <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_notices","part":"site","primary":["id"],"schema":"21","note":"The notice board (notices.php): notices, events, holidays and exam dates."},"properties":{"id":{"type":"keyword"},"kind":{"type":"keyword"},"title":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"body":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"event_date":{"type":"keyword"},"event_time":{"type":"keyword"},"place":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"audience":{"type":"keyword"},"pinned":{"type":"short"},"author":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"owner":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}}}}}
SCO_JSON

index studentcartonline_site_inbox <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_inbox","part":"site","primary":["id"],"schema":"21","note":"Messages from the teachers to students (My account → Messages, and by email)."},"properties":{"id":{"type":"keyword"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"sender":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"to_kind":{"type":"keyword"},"to_value":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"subject":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"body":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"emailed":{"type":"integer"},"owner":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}}}}}
SCO_JSON

index studentcartonline_site_inbox_read <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_inbox_read","part":"site","primary":["message_id","email"],"schema":"21","note":"Which student has opened which message."},"properties":{"message_id":{"type":"keyword"},"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"read_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_site_exam_share <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_exam_share","part":"site","primary":["exam_id"],"schema":"21","note":"Exam sharing (Exam Vault): each exam's share code and the admin's lock.","left_out":["code_hash"]},"properties":{"exam_id":{"type":"integer"},"locked":{"type":"short"},"updated_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"updated_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}}}}}
SCO_JSON

index studentcartonline_site_exam_access <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_exam_access","part":"site","primary":["exam_id","email"],"schema":"21","note":"Which teacher asked for, or may read, another person's exam (Exam Vault → Shared exams)."},"properties":{"exam_id":{"type":"integer"},"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"status":{"type":"keyword"},"how":{"type":"keyword"},"note":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"asked_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"decided_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"decided_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}}}}}
SCO_JSON

index studentcartonline_site_earnings <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_earnings","part":"site","primary":["order_id","kind"],"schema":"21","note":"Teacher earnings: the teacher's share of each paid exam fee (and the share taken back when a fee is given back)."},"properties":{"order_id":{"type":"keyword"},"kind":{"type":"keyword"},"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"exam_id":{"type":"integer"},"student":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"student_name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"paid_paise":{"type":"integer"},"percent":{"type":"integer"},"share_paise":{"type":"integer"},"earned_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_site_payouts <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"site_payouts","part":"site","primary":["id"],"schema":"21","note":"Payouts the teachers ask for from their earnings (Admin → Teacher earnings).","left_out":["account_number"]},"properties":{"id":{"type":"keyword"},"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"amount_paise":{"type":"long"},"method":{"type":"keyword"},"upi":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"account_name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"ifsc":{"type":"keyword"},"bank":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"status":{"type":"keyword"},"note":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"admin_note":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"reference":{"type":"keyword"},"requested_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"decided_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"decided_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"paid_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_teacher_profiles <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_teacher_profiles","part":"tm","primary":["id"],"schema":"21","left_out":["password_hash"]},"properties":{"id":{"type":"long"},"external_user_id":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"phone":{"type":"keyword"},"subject":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"status":{"type":"keyword"},"approved_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"approved_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"last_login_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"updated_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_students <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_students","part":"tm","primary":["id"],"schema":"21","left_out":["password_hash"]},"properties":{"id":{"type":"long"},"external_user_id":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"email":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"status":{"type":"keyword"},"registered_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"updated_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_question_banks <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_question_banks","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"teacher_id":{"type":"long"},"title":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"subject":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"class_level":{"type":"keyword"},"description":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"status":{"type":"keyword"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"updated_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_questions <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_questions","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"bank_id":{"type":"long"},"teacher_id":{"type":"long"},"qtype":{"type":"keyword"},"question_text":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"options_json":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"correct_answer":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"explanation":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"marks":{"type":"scaled_float","scaling_factor":100},"difficulty":{"type":"keyword"},"status":{"type":"keyword"},"review_note":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"reviewed_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"reviewed_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"content_hash":{"type":"keyword"},"deleted_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"updated_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_access_requests <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_access_requests","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"bank_id":{"type":"long"},"requester_teacher_id":{"type":"long"},"owner_teacher_id":{"type":"long"},"want_view":{"type":"short"},"want_use":{"type":"short"},"want_edit":{"type":"short"},"want_download":{"type":"short"},"duration_days":{"type":"long"},"message":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"status":{"type":"keyword"},"pending_guard":{"type":"short"},"decided_by_type":{"type":"keyword"},"decided_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"decided_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"decision_note":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"updated_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_question_permissions <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_question_permissions","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"bank_id":{"type":"long"},"grantee_teacher_id":{"type":"long"},"can_view":{"type":"short"},"can_use_in_exam":{"type":"short"},"can_edit":{"type":"short"},"can_download":{"type":"short"},"granted_by_type":{"type":"keyword"},"granted_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"request_id":{"type":"long"},"starts_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"expires_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"revoked_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"revoked_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"revoke_reason":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"updated_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_question_locks <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_question_locks","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"target_type":{"type":"keyword"},"target_id":{"type":"long"},"reason":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"locked_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"locked_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"unlocked_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"unlocked_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"active_guard":{"type":"short"}}}}
SCO_JSON

index studentcartonline_tm_teacher_exams <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_teacher_exams","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"teacher_id":{"type":"long"},"title":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"description":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"subject":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"class_level":{"type":"keyword"},"price_paise":{"type":"long"},"duration_minutes":{"type":"long"},"visibility":{"type":"keyword"},"status":{"type":"keyword"},"review_note":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"reviewed_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"reviewed_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"deleted_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"updated_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_exam_questions <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_exam_questions","part":"tm","primary":["exam_id","question_id"],"schema":"21"},"properties":{"exam_id":{"type":"long"},"question_id":{"type":"long"},"position":{"type":"long"},"added_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_exam_payments <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_exam_payments","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"exam_id":{"type":"long"},"student_id":{"type":"long"},"teacher_id":{"type":"long"},"amount_paise":{"type":"long"},"currency":{"type":"keyword"},"provider":{"type":"keyword"},"provider_order_id":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"provider_payment_id":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"utr":{"type":"keyword"},"status":{"type":"keyword"},"failure_reason":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"verified_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"verified_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"refunded_paise":{"type":"long"},"refunded_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"updated_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_exam_attempts <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_exam_attempts","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"exam_id":{"type":"long"},"student_id":{"type":"long"},"payment_id":{"type":"long"},"question_ids_json":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"answers_json":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"score":{"type":"scaled_float","scaling_factor":100},"total":{"type":"scaled_float","scaling_factor":100},"started_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"submitted_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_commission_settings <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_commission_settings","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"scope":{"type":"keyword"},"scope_id":{"type":"long"},"teacher_bp":{"type":"long"},"default_price_paise":{"type":"long"},"min_withdrawal_paise":{"type":"long"},"is_current":{"type":"short"},"note":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"created_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_teacher_commissions <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_teacher_commissions","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"payment_id":{"type":"long"},"teacher_id":{"type":"long"},"exam_id":{"type":"long"},"kind":{"type":"keyword"},"gross_paise":{"type":"integer"},"teacher_bp":{"type":"long"},"teacher_paise":{"type":"integer"},"platform_paise":{"type":"integer"},"wallet_txn_id":{"type":"long"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_wallets <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_wallets","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"teacher_id":{"type":"long"},"balance_paise":{"type":"long"},"reserved_paise":{"type":"long"},"total_earned_paise":{"type":"long"},"total_withdrawn_paise":{"type":"long"},"total_adjusted_paise":{"type":"long"},"version":{"type":"long"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"updated_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_wallet_transactions <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_wallet_transactions","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"wallet_id":{"type":"long"},"teacher_id":{"type":"long"},"txn_type":{"type":"keyword"},"balance_change":{"type":"long"},"reserved_change":{"type":"long"},"balance_after":{"type":"long"},"reserved_after":{"type":"long"},"reference_type":{"type":"keyword"},"reference_id":{"type":"long"},"idempotency_key":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"description":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"created_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_wallet_ledger <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_wallet_ledger","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"txn_id":{"type":"long"},"account":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"teacher_id":{"type":"long"},"direction":{"type":"keyword"},"amount_paise":{"type":"long"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_payout_accounts <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_payout_accounts","part":"tm","primary":["id"],"schema":"21","left_out":["account_number_enc"]},"properties":{"id":{"type":"long"},"teacher_id":{"type":"long"},"method":{"type":"keyword"},"label":{"type":"keyword"},"upi_id":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"account_holder":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"account_last4":{"type":"keyword"},"ifsc":{"type":"keyword"},"bank_name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"is_default":{"type":"short"},"status":{"type":"keyword"},"provider_fund_account_id":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"updated_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_withdrawal_requests <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_withdrawal_requests","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"teacher_id":{"type":"long"},"wallet_id":{"type":"long"},"payout_account_id":{"type":"long"},"amount_paise":{"type":"long"},"method":{"type":"keyword"},"account_snapshot":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"status":{"type":"keyword"},"teacher_note":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"admin_note":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"decided_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"decided_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"reference_id":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"paid_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"idempotency_key":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"updated_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_payout_transactions <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_payout_transactions","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"withdrawal_id":{"type":"long"},"provider":{"type":"keyword"},"provider_payout_id":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"amount_paise":{"type":"long"},"status":{"type":"keyword"},"reference_id":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"operator":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"confirmed_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"failure_reason":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"response_excerpt":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"updated_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_admin_audit_logs <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_admin_audit_logs","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"actor_type":{"type":"keyword"},"actor_id":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"action":{"type":"keyword"},"target_type":{"type":"keyword"},"target_id":{"type":"keyword"},"details":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"ip":{"type":"keyword"},"user_agent":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"prev_hash":{"type":"keyword"},"entry_hash":{"type":"keyword"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_notifications <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_notifications","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"recipient_type":{"type":"keyword"},"recipient_id":{"type":"long"},"title":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"body":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"link":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"read_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_webhook_events <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_webhook_events","part":"tm","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"provider":{"type":"keyword"},"event_id":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"event_type":{"type":"keyword"},"payload_sha256":{"type":"keyword"},"status":{"type":"keyword"},"error":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"received_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_tm_rate_limits <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"tm_rate_limits","part":"tm","primary":["bucket","window_start"],"schema":"21"},"properties":{"bucket":{"type":"keyword"},"window_start":{"type":"long"},"hits":{"type":"long"}}}}
SCO_JSON

index studentcartonline_teacher_payment_details <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"teacher_payment_details","part":"tws","primary":["id"],"schema":"21","left_out":["account_number"]},"properties":{"id":{"type":"long"},"teacher_id":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"upi_id":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"upi_mobile":{"type":"keyword"},"qr_file":{"type":"keyword"},"qr_mime":{"type":"keyword"},"account_holder":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"ifsc":{"type":"keyword"},"bank_name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"is_current":{"type":"short"},"created_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_teacher_withdrawal_requests <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"teacher_withdrawal_requests","part":"tws","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"teacher_id":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"teacher_name":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"amount_paise":{"type":"long"},"method":{"type":"keyword"},"details_id":{"type":"long"},"teacher_note":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"status":{"type":"keyword"},"reserve_state":{"type":"keyword"},"wallet_ref":{"type":"keyword"},"active_key":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"admin_remark":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"decided_by":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"decided_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"paid_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"},"updated_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_teacher_withdrawal_history <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"teacher_withdrawal_history","part":"tws","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"request_id":{"type":"long"},"teacher_id":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"actor":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"actor_role":{"type":"keyword"},"action":{"type":"keyword"},"from_status":{"type":"keyword"},"to_status":{"type":"keyword"},"note":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"notified":{"type":"short"},"ip":{"type":"keyword"},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

index studentcartonline_teacher_payment_receipts <<'SCO_JSON'
{"settings":{"number_of_shards":1},"mappings":{"dynamic":"strict","_meta":{"table":"teacher_payment_receipts","part":"tws","primary":["id"],"schema":"21"},"properties":{"id":{"type":"long"},"request_id":{"type":"long"},"teacher_id":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"reference":{"type":"keyword"},"reference_key":{"type":"keyword"},"amount_paise":{"type":"long"},"method":{"type":"keyword"},"paid_on":{"type":"date","format":"yyyy-MM-dd"},"receipt_file":{"type":"keyword"},"receipt_mime":{"type":"keyword"},"admin_id":{"type":"text","fields":{"keyword":{"type":"keyword","ignore_above":256}}},"created_at":{"type":"date","format":"yyyy-MM-dd HH:mm:ss||strict_date_optional_time||epoch_second"}}}}
SCO_JSON

"${CURL[@]}" -X POST "$ES_URL/studentcartonline_*/_refresh" > /dev/null
"${CURL[@]}" "$ES_URL/_cat/indices/studentcartonline_*?v&s=index&h=index,docs.count,store.size"
if [ "$problems" -eq 0 ]; then echo "Done: the studentcartonline_* indexes are ready."; else echo "Done, with $problems problem(s): see above."; exit 1; fi
# End of file (indexes only).
