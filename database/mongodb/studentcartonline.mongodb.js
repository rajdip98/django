// ==============================================================================================================
// Student Cart Online (studentcartonline.in): the database for MongoDB, schema version 21, tables only (no data).
// Made by html_site/db-copies.php (php deploy/make_all_databases.php writes it again after a change of the tables).
// ==============================================================================================================
// HOW TO USE IT
//  1. A MongoDB 6 or newer: a free cluster on MongoDB Atlas (mongodb.com/atlas), or your own server.
//  2. The MongoDB Shell, mongosh (mongodb.com/try/download/shell).
//  3. mongosh "mongodb+srv://USER:PASSWORD@your-cluster.mongodb.net/" --file this file   (own computer: mongosh --file this file).
//     It makes the database "studentcartonline": one collection per table, with rules for each field and the same indexes.
//     Run it again at any time: documents are replaced, never doubled. _id is the row's primary key.
//
// TABLES
//  The website (html_site/site-db.php):
//    site_meta                    The database's own notes: its version (schema), when it was made, the next ex…
//    site_students                Student accounts (register.php). Students log in with their email and passwor…
//    site_exams                   Exams written in Admin → Exams.
//    site_questions               The questions of each exam.
//    site_attempts                Every exam a student started or finished, with the questions they got and the…
//    site_messages                Messages sent with the contact page form.
//    site_registrations           Every registration form sent (a copy, kept even if the account is removed).
//    site_certificates            Certificates (Admin → Certificates). Anyone can check one at certificate.php …
//    site_replies                 Replies to contact messages: the AI's drafts and the emails sent.
//    site_products                Shop items: e-books, notes, question banks and video courses (Admin → Shop, A…
//    site_orders                  Shop orders and exam fees. The download or exam opens only when the payment i…
//    site_wallets                 The wallet (Admin → Wallet): what each student has in it.
//    site_wallet_tx               Every change to a wallet: money added, spent, given back or changed by the ad…
//    site_refunds                 Money given back for an order (Shop → Refunds & returns), asked for by the st…
//    site_slides                  The home page's sliders (Admin → Settings → Home page sliders).
//    site_chats                   The "Ask us" chat on the website (chat.php; Admin → AI Assistant → Website ch…
//    site_auto_log                What the AI automation did by itself (Admin → AI Automation → Activity).
//    site_feedback                The AI's feedback for a student on a finished exam (shown with the result).
//    site_signins                 The admin's sign-in history: passwords, emailed codes, trusted browsers and s…
//    site_trusted                 Browsers an admin trusted for 30 days after typing the emailed code.
//    site_payment_claims          UTRs and screenshots that paid for an order: each can pay for one order only.
//    site_school_items            The lists in Admin → School: classes, sections and subjects.
//    site_groups                  Student groups (Admin → School → Groups); an exam can be given to some groups…
//    site_group_members           Who is in each group.
//    site_staff                   System admins, teachers and office staff who sign in to the admin with their …
//    site_parents                 Parents who sign in to the parent portal (parent.php); their children give th…
//    site_library                 The study library (library.php): PDFs of books, notes and question banks the …
//    site_notices                 The notice board (notices.php): notices, events, holidays and exam dates.
//    site_inbox                   Messages from the teachers to students (My account → Messages, and by email).
//    site_inbox_read              Which student has opened which message.
//    site_exam_share              Exam sharing (Exam Vault): each exam's share code and the admin's lock.
//    site_exam_access             Which teacher asked for, or may read, another person's exam (Exam Vault → Sha…
//    site_earnings                Teacher earnings: the teacher's share of each paid exam fee (and the share ta…
//    site_payouts                 Payouts the teachers ask for from their earnings (Admin → Teacher earnings).
//  Teacher Enterprise (teacher_enterprise_module): tables starting with tm_:
//    tm_teacher_profiles
//    tm_students
//    tm_question_banks
//    tm_questions
//    tm_access_requests
//    tm_question_permissions
//    tm_question_locks
//    tm_teacher_exams
//    tm_exam_questions
//    tm_exam_payments
//    tm_exam_attempts
//    tm_commission_settings
//    tm_teacher_commissions
//    tm_wallets
//    tm_wallet_transactions
//    tm_wallet_ledger
//    tm_payout_accounts
//    tm_withdrawal_requests
//    tm_payout_transactions
//    tm_admin_audit_logs
//    tm_notifications
//    tm_webhook_events
//    tm_rate_limits
//  Withdrawal approvals (html_site/teacher_withdrawal_system.php):
//    teacher_payment_details
//    teacher_withdrawal_requests
//    teacher_withdrawal_history
//    teacher_payment_receipts
// ==============================================================================================================

const sco = db.getSiblingDB('studentcartonline');
const counts = {};
let problems = 0;

// Makes the collection (once) with its rules, or puts the new rules on it; then its indexes.
function table(name, schema, indexes) {
  if (sco.getCollectionNames().indexOf(name) < 0) {
    sco.createCollection(name, { validator: { $jsonSchema: schema } });
  } else {
    sco.runCommand({ collMod: name, validator: { $jsonSchema: schema } });
  }
  indexes.forEach(([keys, options]) => sco.getCollection(name).createIndex(keys, options));
  counts[name] = 0;
}

// Puts in the documents; one with the same _id is replaced.
function rows(name, docs) {
  try {
    sco.getCollection(name).bulkWrite(docs.map(d => ({ replaceOne: { filter: { _id: d._id }, replacement: d, upsert: true } })), { ordered: false });
  } catch (e) {
    problems++;
    print('PROBLEM in ' + name + ': ' + e.message);
  }
  counts[name] += docs.length;
}

// site_meta: The database's own notes: its version (schema), when it was made, the next exam number.
table('site_meta', {"bsonType":"object","required":["_id","name","value"],"properties":{"_id":{"description":"The row's primary key (name)"},"name":{"bsonType":"string","description":"schema, created, next_exam_id, copied…"},"value":{"bsonType":"string","description":"Its value"}},"title":"The database's own notes: its version (schema), when it was made, the next exam number."},
  [[{"name":1}, {"name":"primary","unique":true}]]);

// site_students: Student accounts (register.php). Students log in with their email and password.
table('site_students', {"bsonType":"object","required":["_id","email","first_name","last_name","phone","learner_type","board","class_level","institution","guardian_email","password_hash","created_at","section","subject","chapter","id_code"],"properties":{"_id":{"description":"The row's primary key (email)"},"email":{"bsonType":"string","description":"Log-in email, in small letters"},"first_name":{"bsonType":"string"},"last_name":{"bsonType":"string"},"phone":{"bsonType":"string"},"learner_type":{"bsonType":"string","description":"student, teacher, parent…"},"board":{"bsonType":"string","description":"CBSE, ICSE, WBBSE…"},"class_level":{"bsonType":"string","description":"Class, e.g. 10"},"institution":{"bsonType":"string"},"guardian_email":{"bsonType":"string","description":"Parent / guardian email (optional)"},"password_hash":{"bsonType":"string","description":"The password, scrambled with password_hash() (never the password itself)"},"reset_hash":{"bsonType":["string","null"],"description":"\"Forgot password\" link (SHA-256 of its token)"},"reset_until":{"bsonType":["long","null"],"description":"When that link stops working (Unix time)"},"created_at":{"bsonType":"date"},"section":{"bsonType":"string"},"subject":{"bsonType":"string","description":"The subject the student studies now (their exams are chosen by it)"},"chapter":{"bsonType":"string","description":"The chapter the student studies now"},"id_code":{"bsonType":"string","description":"The student's ID number, kept when they change their email (empty: made from the email)"}},"title":"Student accounts (register.php). Students log in with their email and password."},
  [[{"email":1}, {"name":"primary","unique":true}]]);

// site_exams: Exams written in Admin → Exams.
table('site_exams', {"bsonType":"object","required":["_id","id","title","subject","class_level","chapter","description","duration_minutes","pass_percent","attempts_allowed","questions_per_attempt","shuffle_questions","shuffle_options","negative_marks","show_answers","published","created_at","lock_screen","lock_limit","group_ids","board","fee_paise","one_by_one","owner"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long","description":"Exam number (exam.php?id=…)"},"title":{"bsonType":"string"},"subject":{"bsonType":"string"},"class_level":{"bsonType":"string"},"chapter":{"bsonType":"string","description":"Chapter (used on certificates)"},"description":{"bsonType":"string"},"duration_minutes":{"bsonType":"long","description":"Time allowed"},"pass_percent":{"bsonType":"long","description":"Percentage needed to pass"},"attempts_allowed":{"bsonType":"long","description":"0 = any number"},"questions_per_attempt":{"bsonType":"long","description":"0 = all questions"},"shuffle_questions":{"bsonType":"int","description":"1 = mixed order for each student"},"shuffle_options":{"bsonType":"int","description":"1 = options in mixed order"},"negative_marks":{"bsonType":"decimal","description":"Marks taken away for a wrong answer"},"show_answers":{"bsonType":"int","description":"1 = students see the right answers after the exam"},"published":{"bsonType":"int","description":"1 = open for students"},"created_at":{"bsonType":"date"},"lock_screen":{"bsonType":"int","description":"1 = the exam runs in full screen; leaving it is counted"},"lock_limit":{"bsonType":"long","description":"The exam is sent by itself after leaving this many times (0 = only counted)"},"group_ids":{"bsonType":"string"},"board":{"bsonType":"string","description":"CBSE, TBSE… (empty: for every board)"},"fee_paise":{"bsonType":"long","description":"Fee for each attempt in paise (-1 = the site's exam fee, 0 = free)"},"one_by_one":{"bsonType":"int","description":"1 = one question at a time"},"owner":{"bsonType":"string","description":"Exam Vault: the email of the teacher who made it (empty: the main admin); only they and the admins open it"}},"title":"Exams written in Admin → Exams."},
  [[{"id":1}, {"name":"primary","unique":true}]]);

// site_questions: The questions of each exam.
table('site_questions', {"bsonType":"object","required":["_id","exam_id","id","sort_order","question_type","question","options","answer","explanation","marks","page","level","topic"],"properties":{"_id":{"description":"The row's primary key (exam_id, id)"},"exam_id":{"bsonType":"long","description":"site_exams.id"},"id":{"bsonType":"string","description":"Question id inside the exam"},"sort_order":{"bsonType":"long","description":"Position in the exam"},"question_type":{"bsonType":"string","description":"mcq, true_false or fill_blank"},"question":{"bsonType":"string"},"options":{"bsonType":"string","description":"The choices (JSON list)"},"answer":{"bsonType":"string","description":"Right option number, or the right text (several separated by |)"},"explanation":{"bsonType":"string"},"marks":{"bsonType":"long"},"page":{"bsonType":"string","description":"Page of the PDF it came from"},"level":{"bsonType":"string"},"topic":{"bsonType":"string"}},"title":"The questions of each exam."},
  [[{"exam_id":1,"id":1}, {"name":"primary","unique":true}],
   [{"exam_id":1,"sort_order":1}, {"name":"site_questions_order"}]]);

// site_attempts: Every exam a student started or finished, with the questions they got and their answers.
table('site_attempts', {"bsonType":"object","required":["_id","id","exam_id","exam_title","email","name","status","started","deadline","negative_marks","pass_percent","show_answers","questions","answers","lock_screen","lock_limit","leaves","lock_state","one_by_one","position","try_number","order_id"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"string","description":"Attempt id (exam.php?result=…)"},"exam_id":{"bsonType":"long"},"exam_title":{"bsonType":"string"},"email":{"bsonType":"string"},"name":{"bsonType":"string"},"status":{"bsonType":"string","description":"running or done"},"started":{"bsonType":"long","description":"Unix time"},"deadline":{"bsonType":"long","description":"Unix time"},"submitted":{"bsonType":["long","null"],"description":"Unix time"},"negative_marks":{"bsonType":"decimal"},"pass_percent":{"bsonType":"long"},"show_answers":{"bsonType":"int"},"questions":{"bsonType":"string","description":"The questions as given to the student (JSON)"},"answers":{"bsonType":"string","description":"The student's answers (JSON)"},"score":{"bsonType":["decimal","null"]},"total_marks":{"bsonType":["long","null"]},"correct":{"bsonType":["long","null"]},"wrong":{"bsonType":["long","null"]},"unanswered":{"bsonType":["long","null"]},"percentage":{"bsonType":["decimal","null"],"description":"Score in %"},"passed":{"bsonType":["int","null"],"description":"1 = passed"},"note":{"bsonType":["string","null"],"description":"e.g. \"time ran out\""},"lock_screen":{"bsonType":"int","description":"1 = taken in full screen"},"lock_limit":{"bsonType":"long","description":"Leaves allowed before it is sent by itself (0 = no limit)"},"leaves":{"bsonType":"long","description":"Times the student left full screen, the tab or the window"},"lock_state":{"bsonType":"string","description":"When they left and came back (JSON)"},"one_by_one":{"bsonType":"int","description":"1 = one question at a time"},"position":{"bsonType":"long","description":"The question the student is on (0 = the first)"},"try_number":{"bsonType":"long","description":"1 = first attempt, 2 = first retest…"},"order_id":{"bsonType":"string","description":"The paid exam fee (site_orders.id) this attempt used"},"q_times":{"bsonType":["string","null"],"description":"Seconds on each question, and when each was answered (JSON; Admin → Online Exam → Exam timing)"}},"title":"Every exam a student started or finished, with the questions they got and their answers."},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"email":1,"exam_id":1}, {"name":"site_attempts_student"}],
   [{"status":1,"submitted":1}, {"name":"site_attempts_done"}]]);

// site_messages: Messages sent with the contact page form.
table('site_messages', {"bsonType":"object","required":["_id","id","seq","created_at","name","email","phone","topic","message"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"string"},"seq":{"bsonType":"long","description":"Running number"},"created_at":{"bsonType":"date"},"name":{"bsonType":"string"},"email":{"bsonType":"string"},"phone":{"bsonType":"string"},"topic":{"bsonType":"string"},"message":{"bsonType":"string"},"answered_at":{"bsonType":["date","null"],"description":"When the admin marked it answered (empty: waiting)"}},"title":"Messages sent with the contact page form."},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"seq":1}, {"name":"site_messages_seq"}]]);

// site_registrations: Every registration form sent (a copy, kept even if the account is removed).
table('site_registrations', {"bsonType":"object","required":["_id","id","seq","created_at","first_name","last_name","email","phone","learner_type","board","class_level","institution","guardian_email"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"string"},"seq":{"bsonType":"long","description":"Running number"},"created_at":{"bsonType":"date"},"first_name":{"bsonType":"string"},"last_name":{"bsonType":"string"},"email":{"bsonType":"string"},"phone":{"bsonType":"string"},"learner_type":{"bsonType":"string"},"board":{"bsonType":"string"},"class_level":{"bsonType":"string"},"institution":{"bsonType":"string"},"guardian_email":{"bsonType":"string"}},"title":"Every registration form sent (a copy, kept even if the account is removed)."},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"email":1}, {"name":"site_registrations_email"}],
   [{"seq":1}, {"name":"site_registrations_seq"}]]);

// site_certificates: Certificates (Admin → Certificates). Anyone can check one at certificate.php with its code.
table('site_certificates', {"bsonType":"object","required":["_id","code","email","name","title","line","course","score","issued_on","design","signer","signer_role","created_at","class_level","subject","chapter","marks","percent","message","ai_name","owner"],"properties":{"_id":{"description":"The row's primary key (code)"},"code":{"bsonType":"string","description":"Certificate number, e.g. SCO-7K3M-Q9XP"},"email":{"bsonType":"string","description":"Student's email (it shows in their account)"},"name":{"bsonType":"string"},"title":{"bsonType":"string","description":"e.g. Certificate of Merit"},"line":{"bsonType":"string","description":"e.g. \"for outstanding performance in\""},"course":{"bsonType":"string","description":"Exam, course or event"},"score":{"bsonType":"string","description":"Grade or rank (older certificates)"},"issued_on":{"bsonType":"string","description":"Date (YYYY-MM-DD)"},"design":{"bsonType":"string","description":"classic, modern…"},"signer":{"bsonType":"string"},"signer_role":{"bsonType":"string"},"attempt_id":{"bsonType":["string","null"],"description":"site_attempts.id when made from a result"},"exam_id":{"bsonType":["long","null"],"description":"site_exams.id"},"revoked_at":{"bsonType":["date","null"],"description":"When it was cancelled (empty: valid)"},"created_at":{"bsonType":"date"},"class_level":{"bsonType":"string"},"subject":{"bsonType":"string"},"chapter":{"bsonType":"string"},"marks":{"bsonType":"string"},"percent":{"bsonType":"string"},"message":{"bsonType":"string","description":"Short message for the student (written by the AI or the admin)"},"ai_name":{"bsonType":"string","description":"Gemini or Claude when the AI wrote the wording"},"owner":{"bsonType":"string","description":"The teacher who made it by hand (empty: the main admin); other teachers do not see it"}},"title":"Certificates (Admin → Certificates). Anyone can check one at certificate.php with its code."},
  [[{"code":1}, {"name":"primary","unique":true}],
   [{"email":1}, {"name":"site_certificates_email"}],
   [{"attempt_id":1}, {"name":"site_certificates_attempt"}]]);

// site_replies: Replies to contact messages: the AI's drafts and the emails sent.
table('site_replies', {"bsonType":"object","required":["_id","id","message_id","created_at","status","source","ai_name","category","need","needs_human","subject","body","error"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"string"},"message_id":{"bsonType":"string","description":"site_messages.id"},"created_at":{"bsonType":"date"},"status":{"bsonType":"string","description":"draft, sent or failed"},"source":{"bsonType":"string","description":"ai or admin"},"ai_name":{"bsonType":"string"},"category":{"bsonType":"string","description":"exam, account, payment, complaint…"},"need":{"bsonType":"string","description":"What the person needs, in one line (by the AI)"},"needs_human":{"bsonType":"int","description":"1 = the AI said a person must answer"},"subject":{"bsonType":"string"},"body":{"bsonType":"string"},"error":{"bsonType":"string"},"sent_at":{"bsonType":["date","null"]}},"title":"Replies to contact messages: the AI's drafts and the emails sent."},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"message_id":1}, {"name":"site_replies_message"}]]);

// site_products: Shop items: e-books, notes, question banks and video courses (Admin → Shop, Admin → Video courses).
table('site_products', {"bsonType":"object","required":["_id","id","kind","title","description","class_level","subject","price_paise","file_name","file_path","file_size","pages","published","cover","duration_minutes","sort_order","created_at","updated_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"string"},"kind":{"bsonType":"string","description":"ebook, notes, questionbank or video"},"title":{"bsonType":"string"},"description":{"bsonType":"string"},"class_level":{"bsonType":"string"},"subject":{"bsonType":"string"},"price_paise":{"bsonType":"long","description":"Price in paise (4900 = ₹49)"},"file_name":{"bsonType":"string","description":"Name the buyer's download gets"},"file_path":{"bsonType":"string","description":"Stored file in contact-messages/shop/files (outside public_html)"},"file_size":{"bsonType":"long","description":"Bytes"},"pages":{"bsonType":"string"},"published":{"bsonType":"int","description":"1 = on sale"},"cover":{"bsonType":"string","description":"Cover photo in contact-messages/shop/covers ('' = none)"},"duration_minutes":{"bsonType":"long","description":"Running time of a video course, in minutes (30–180)"},"sort_order":{"bsonType":"long","description":"Smaller first in the shop"},"created_at":{"bsonType":"date"},"updated_at":{"bsonType":"date"}},"title":"Shop items: e-books, notes, question banks and video courses (Admin → Shop, Admin → Video courses)."},
  [[{"id":1}, {"name":"primary","unique":true}]]);

// site_orders: Shop orders and exam fees. The download or exam opens only when the payment is approved (by the admin, by the AI when every check passed, from the wallet, or online when Razorpay or PhonePe confirms it).
table('site_orders', {"bsonType":"object","required":["_id","id","product_id","product_title","email","name","amount_paise","status","utr","paid_from","screenshot","ai_verdict","ai_notes","ai_name","admin_note","downloads","created_at","admin_mail","shot_hash","decided_by","ai_checks","pay_method","gw_link","gw_url","gw_until","gw_payment","refunded_paise","reminded","gw_via"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"string","description":"Order id (order.php?id=…; shown as SC-XXXXXXXX)"},"product_id":{"bsonType":"string","description":"site_products.id (exam:N = the fee of exam N)"},"product_title":{"bsonType":"string"},"email":{"bsonType":"string"},"name":{"bsonType":"string"},"amount_paise":{"bsonType":"long","description":"Amount in paise"},"status":{"bsonType":"string","description":"awaiting_payment, submitted, approved, rejected or refunded"},"utr":{"bsonType":"string","description":"The 12-digit UPI reference number the buyer sent"},"paid_from":{"bsonType":"string","description":"Buyer's UPI ID or bank name (optional)"},"screenshot":{"bsonType":"string","description":"Payment screenshot in contact-messages/shop/shots"},"submitted_at":{"bsonType":["date","null"]},"ai_verdict":{"bsonType":"string","description":"ok, suspicious, fake or unchecked (the AI's look at the screenshot)"},"ai_notes":{"bsonType":"string","description":"What the AI and the UTR rules found"},"ai_name":{"bsonType":"string"},"admin_note":{"bsonType":"string","description":"Note or reason sent to the buyer"},"decided_at":{"bsonType":["date","null"]},"downloads":{"bsonType":"long","description":"Times downloaded"},"created_at":{"bsonType":"date"},"admin_mail":{"bsonType":"string","description":"The email asking the admins to check the UTR: sent, failed or none"},"shot_hash":{"bsonType":"string","description":"SHA-256 of the screenshot (the same picture cannot pay for two orders)"},"decided_by":{"bsonType":"string","description":"admin, ai (approved by the AI when every check passed), wallet or online (paid through the payment gateway)"},"ai_checks":{"bsonType":"string","description":"The checks for approval by the AI, one per line (✓ passed, ✗ failed)"},"pay_method":{"bsonType":"string","description":"How it was paid: empty = UPI with the UTR, wallet, or online (Razorpay or PhonePe: see gw_via)"},"gw_link":{"bsonType":"string","description":"The Razorpay payment link, or the PhonePe merchant order id, made for this order"},"gw_url":{"bsonType":"string","description":"The page the buyer pays on"},"gw_until":{"bsonType":"long","description":"When that payment page expires (Unix time)"},"gw_payment":{"bsonType":"string","description":"The Razorpay payment ID or PhonePe transaction ID that paid the order"},"refunded_paise":{"bsonType":"long","description":"Money given back, in paise (to the wallet or the bank)"},"reminded":{"bsonType":"int","description":"1 = the AI automation reminded the buyer to pay"},"gw_via":{"bsonType":"string","description":"The payment gateway of gw_link: razorpay or phonepe (instamojo: older orders)"}},"title":"Shop orders and exam fees. The download or exam opens only when the payment is approved (by the admin, by the AI when every check passed, from the wallet, or online when Razorpay or PhonePe confirms it)."},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"email":1}, {"name":"site_orders_email"}],
   [{"utr":1}, {"name":"site_orders_utr"}],
   [{"status":1}, {"name":"site_orders_status"}]]);

// site_wallets: The wallet (Admin → Wallet): what each student has in it.
table('site_wallets', {"bsonType":"object","required":["_id","email","balance_paise","updated_at"],"properties":{"_id":{"description":"The row's primary key (email)"},"email":{"bsonType":"string","description":"site_students.email"},"balance_paise":{"bsonType":"long","description":"Money in the wallet, in paise (10000 = ₹100)"},"updated_at":{"bsonType":"date"}},"title":"The wallet (Admin → Wallet): what each student has in it."},
  [[{"email":1}, {"name":"primary","unique":true}]]);

// site_wallet_tx: Every change to a wallet: money added, spent, given back or changed by the admin.
table('site_wallet_tx', {"bsonType":"object","required":["_id","id","email","amount_paise","balance_paise","kind","ref","note","created_by","created_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"string","description":"The time it was made (microseconds, in hex) and random letters, so the ids sort oldest to newest"},"email":{"bsonType":"string"},"amount_paise":{"bsonType":"long","description":"Paise added (+) or taken (−)"},"balance_paise":{"bsonType":"long","description":"What the wallet had after it"},"kind":{"bsonType":"string","description":"topup, purchase, refund, reversal, bonus or adjust"},"ref":{"bsonType":"string","description":"The order (site_orders.id), if any"},"note":{"bsonType":"string"},"created_by":{"bsonType":"string","description":"student, admin, ai, online, or the email of the teacher who did it"},"created_at":{"bsonType":"date"}},"title":"Every change to a wallet: money added, spent, given back or changed by the admin."},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"email":1,"created_at":1}, {"name":"site_wallet_tx_email"}]]);

// site_refunds: Money given back for an order (Shop → Refunds & returns), asked for by the student or done by the admin or by itself.
table('site_refunds', {"bsonType":"object","required":["_id","id","order_id","email","amount_paise","reason","message","status","refund_to","gw_via","gw_refund","gw_state","note","auto","created_at","decided_by"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"string","description":"The time it was made (microseconds, in hex) and random letters"},"order_id":{"bsonType":"string","description":"site_orders.id"},"email":{"bsonType":"string"},"amount_paise":{"bsonType":"long"},"reason":{"bsonType":"string","description":"exam_cancelled, download, duplicate, admin or other"},"message":{"bsonType":"string","description":"What the student wrote, or why it was made"},"status":{"bsonType":"string","description":"requested (waiting for the admin), waiting (the website looks again later), refunded, declined, fixed or manual (to pay back by hand)"},"refund_to":{"bsonType":"string","description":"wallet or bank"},"gw_via":{"bsonType":"string","description":"razorpay or phonepe (instamojo: older ones), for a refund to the bank"},"gw_refund":{"bsonType":"string","description":"The refund's id at Razorpay, or the id this website gave it at PhonePe"},"gw_state":{"bsonType":"string","description":"pending, done or failed (refunds to the bank)"},"note":{"bsonType":"string"},"auto":{"bsonType":"int","description":"1 = done by the website by itself"},"created_at":{"bsonType":"date"},"decided_at":{"bsonType":["date","null"]},"decided_by":{"bsonType":"string","description":"Who decided it"},"checked_at":{"bsonType":["date","null"],"description":"When the bank refund was last asked about"}},"title":"Money given back for an order (Shop → Refunds & returns), asked for by the student or done by the admin or by itself."},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"order_id":1}, {"name":"site_refunds_order"}],
   [{"status":1}, {"name":"site_refunds_status"}]]);

// site_slides: The home page's sliders (Admin → Settings → Home page sliders).
table('site_slides', {"bsonType":"object","required":["_id","id","kind","category","title","body","link","button","icon","image","sort_order","published","created_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"string"},"kind":{"bsonType":"string","description":"hero (a big slide at the top) or feature (a card in the features slider)"},"category":{"bsonType":"string","description":"exam, notice, notes, pdf, ebook, video or other"},"title":{"bsonType":"string"},"body":{"bsonType":"string"},"link":{"bsonType":"string","description":"Where its button goes"},"button":{"bsonType":"string"},"icon":{"bsonType":"string","description":"An emoji for a feature card"},"image":{"bsonType":"string","description":"The picture's name in the private shop/slides folder"},"sort_order":{"bsonType":"long"},"published":{"bsonType":"int","description":"1 = shown on the home page"},"created_at":{"bsonType":"date"}},"title":"The home page's sliders (Admin → Settings → Home page sliders)."},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"kind":1}, {"name":"site_slides_kind"}]]);

// site_chats: The "Ask us" chat on the website (chat.php; Admin → AI Assistant → Website chat).
table('site_chats', {"bsonType":"object","required":["_id","id","created_at","updated_at","page","turns","asked","name","email","phone","message_id","ai_name"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"string","description":"The chat's random key (kept in the visitor's browser tab)"},"created_at":{"bsonType":"date"},"updated_at":{"bsonType":"date"},"page":{"bsonType":"string","description":"The page the chat started on"},"turns":{"bsonType":"string","description":"The conversation as JSON: [{\"who\": \"you\" (the visitor) or \"ai\", \"text\": …, \"at\": …}, …]"},"asked":{"bsonType":"long","description":"How many messages the visitor sent"},"name":{"bsonType":"string","description":"The name the visitor gave, if any"},"email":{"bsonType":"string","description":"The email address the visitor gave, if any"},"phone":{"bsonType":"string","description":"The phone number the visitor gave, if any"},"message_id":{"bsonType":"string","description":"site_messages.id: the chat saved for the team once the visitor left a phone number or email"},"ai_name":{"bsonType":"string","description":"Gemini or Claude: the AI that answered last"}},"title":"The \"Ask us\" chat on the website (chat.php; Admin → AI Assistant → Website chat)."},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"updated_at":1}, {"name":"site_chats_time"}]]);

// site_auto_log: What the AI automation did by itself (Admin → AI Automation → Activity).
table('site_auto_log', {"bsonType":"object","required":["_id","id","created_at","job","status","title","detail","ai_name"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"string"},"created_at":{"bsonType":"date"},"job":{"bsonType":"string","description":"payments, close_exams, feedback, reminders, replies, digest, cleanup, assistant, paycheck (the automatic transaction check) or refunds"},"status":{"bsonType":"string","description":"ok, error or info"},"title":{"bsonType":"string","description":"What happened, in one line"},"detail":{"bsonType":"string","description":"More about it"},"ai_name":{"bsonType":"string","description":"Gemini or Claude when an AI was asked"}},"title":"What the AI automation did by itself (Admin → AI Automation → Activity)."},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"created_at":1}, {"name":"site_auto_log_time"}]]);

// site_feedback: The AI's feedback for a student on a finished exam (shown with the result).
table('site_feedback', {"bsonType":"object","required":["_id","attempt_id","email","body","ai_name","emailed","created_at"],"properties":{"_id":{"description":"The row's primary key (attempt_id)"},"attempt_id":{"bsonType":"string","description":"site_attempts.id"},"email":{"bsonType":"string"},"body":{"bsonType":"string","description":"The feedback"},"ai_name":{"bsonType":"string"},"emailed":{"bsonType":"int","description":"1 = emailed to the student"},"created_at":{"bsonType":"date"}},"title":"The AI's feedback for a student on a finished exam (shown with the result)."},
  [[{"attempt_id":1}, {"name":"primary","unique":true}],
   [{"email":1}, {"name":"site_feedback_email"}]]);

// site_signins: The admin's sign-in history: passwords, emailed codes, trusted browsers and security changes (Settings → Security).
table('site_signins', {"bsonType":"object","required":["_id","id","created_at","who","event","ok","ip","agent","detail"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"string"},"created_at":{"bsonType":"date"},"who":{"bsonType":"string","description":"owner (the main admin) or staff:email"},"event":{"bsonType":"string","description":"signed_in, password_wrong, code_sent, code_wrong, backup_used, trusted, tfa_on, …"},"ok":{"bsonType":"int","description":"1 = it went through"},"ip":{"bsonType":"string","description":"The internet address"},"agent":{"bsonType":"string","description":"The browser"},"detail":{"bsonType":"string"}},"title":"The admin's sign-in history: passwords, emailed codes, trusted browsers and security changes (Settings → Security)."},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"who":1,"created_at":1}, {"name":"site_signins_who"}]]);

// site_trusted: Browsers an admin trusted for 30 days after typing the emailed code.
table('site_trusted', {"bsonType":"object","required":["_id","id","token_hash","who","pw_tag","created_at","expires_at","last_used","ip","agent"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"string"},"token_hash":{"bsonType":"string","description":"SHA-256 of the browser's secret (the secret itself is only in the browser's cookie)"},"who":{"bsonType":"string","description":"owner or staff:email"},"pw_tag":{"bsonType":"string","description":"A tag of the password at the time: a new password ends the trust"},"created_at":{"bsonType":"date"},"expires_at":{"bsonType":"date"},"last_used":{"bsonType":"date"},"ip":{"bsonType":"string"},"agent":{"bsonType":"string"}},"title":"Browsers an admin trusted for 30 days after typing the emailed code."},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"who":1}, {"name":"site_trusted_who"}]]);

// site_payment_claims: UTRs and screenshots that paid for an order: each can pay for one order only.
table('site_payment_claims', {"bsonType":"object","required":["_id","claim","order_id","created_at"],"properties":{"_id":{"description":"The row's primary key (claim)"},"claim":{"bsonType":"string","description":"utr:<12 digits>, shot:<SHA-256 of the screenshot>, gw:<Razorpay payment ID> or pp:<PhonePe transaction ID>"},"order_id":{"bsonType":"string","description":"site_orders.id"},"created_at":{"bsonType":"date"}},"title":"UTRs and screenshots that paid for an order: each can pay for one order only."},
  [[{"claim":1}, {"name":"primary","unique":true}]]);

// site_school_items: The lists in Admin → School: classes, sections and subjects.
table('site_school_items', {"bsonType":"object","required":["_id","kind","name","sort_order"],"properties":{"_id":{"description":"The row's primary key (kind, name)"},"kind":{"bsonType":"string","description":"class, section or subject"},"name":{"bsonType":"string","description":"The name shown (for example 9, A or Science)"},"sort_order":{"bsonType":"long","description":"Order in the list"}},"title":"The lists in Admin → School: classes, sections and subjects."},
  [[{"kind":1,"name":1}, {"name":"primary","unique":true}]]);

// site_groups: Student groups (Admin → School → Groups); an exam can be given to some groups only.
table('site_groups', {"bsonType":"object","required":["_id","id","name","note","created_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"name":{"bsonType":"string","description":"The group's name"},"note":{"bsonType":"string","description":"A note for the teachers"},"created_at":{"bsonType":"date"}},"title":"Student groups (Admin → School → Groups); an exam can be given to some groups only."},
  [[{"id":1}, {"name":"primary","unique":true}]]);

// site_group_members: Who is in each group.
table('site_group_members', {"bsonType":"object","required":["_id","group_id","email"],"properties":{"_id":{"description":"The row's primary key (group_id, email)"},"group_id":{"bsonType":"long","description":"site_groups.id"},"email":{"bsonType":"string","description":"site_students.email"}},"title":"Who is in each group."},
  [[{"group_id":1,"email":1}, {"name":"primary","unique":true}],
   [{"email":1}, {"name":"site_group_members_email"}]]);

// site_staff: System admins, teachers and office staff who sign in to the admin with their email, and the parts each may use.
table('site_staff', {"bsonType":"object","required":["_id","email","name","phone","subject","role","permissions","password_hash","active","created_at","vault_hash","payout_upi","payout_name","payout_account","payout_ifsc","payout_bank"],"properties":{"_id":{"description":"The row's primary key (email)"},"email":{"bsonType":"string"},"name":{"bsonType":"string"},"phone":{"bsonType":"string"},"subject":{"bsonType":"string"},"role":{"bsonType":"string","description":"admin, teacher, class_teacher, office or manager"},"permissions":{"bsonType":"string","description":"The parts of the admin they may use, comma separated"},"password_hash":{"bsonType":"string","description":"Their password, hashed (never stored as text)"},"active":{"bsonType":"int","description":"1 = may sign in, 0 = turned off"},"created_at":{"bsonType":"date"},"last_login":{"bsonType":["date","null"]},"reset_hash":{"bsonType":["string","null"],"description":"SHA-256 of the emailed link to choose a password"},"reset_until":{"bsonType":["long","null"],"description":"When that link stops working (Unix time)"},"vault_hash":{"bsonType":"string","description":"Exam Vault: their own password for opening exams, hashed (empty: not chosen yet)"},"payout_upi":{"bsonType":"string","description":"Teacher earnings: the UPI ID their payouts go to"},"payout_name":{"bsonType":"string","description":"The name on their bank account"},"payout_account":{"bsonType":"string","description":"Their bank account number"},"payout_ifsc":{"bsonType":"string","description":"Its IFSC code"},"payout_bank":{"bsonType":"string","description":"The bank and branch"}},"title":"System admins, teachers and office staff who sign in to the admin with their email, and the parts each may use."},
  [[{"email":1}, {"name":"primary","unique":true}]]);

// site_parents: Parents who sign in to the parent portal (parent.php); their children give this email as the parent's.
table('site_parents', {"bsonType":"object","required":["_id","email","name","phone","password_hash","active","created_at"],"properties":{"_id":{"description":"The row's primary key (email)"},"email":{"bsonType":"string"},"name":{"bsonType":"string"},"phone":{"bsonType":"string"},"password_hash":{"bsonType":"string","description":"Their password, hashed (empty until they choose it with the emailed link)"},"active":{"bsonType":"int","description":"1 = may sign in, 0 = turned off"},"created_at":{"bsonType":"date"},"last_login":{"bsonType":["date","null"]},"reset_hash":{"bsonType":["string","null"],"description":"SHA-256 of the emailed link to choose a password"},"reset_until":{"bsonType":["long","null"],"description":"When that link stops working (Unix time)"}},"title":"Parents who sign in to the parent portal (parent.php); their children give this email as the parent's."},
  [[{"email":1}, {"name":"primary","unique":true}]]);

// site_library: The study library (library.php): PDFs of books, notes and question banks the teachers upload.
table('site_library', {"bsonType":"object","required":["_id","id","kind","title","subject","class_level","description","file_name","file_path","file_size","uploaded_by","downloads","published","created_at","owner"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"string"},"kind":{"bsonType":"string","description":"book, notes or qbank"},"title":{"bsonType":"string"},"subject":{"bsonType":"string"},"class_level":{"bsonType":"string"},"description":{"bsonType":"string"},"file_name":{"bsonType":"string"},"file_path":{"bsonType":"string","description":"The PDF's name in the private shop folder"},"file_size":{"bsonType":"long","description":"Size in bytes"},"uploaded_by":{"bsonType":"string","description":"The teacher or admin who uploaded it"},"downloads":{"bsonType":"long","description":"Times opened or downloaded"},"published":{"bsonType":"int","description":"1 = students see it"},"created_at":{"bsonType":"date"},"owner":{"bsonType":"string","description":"The email of the teacher who uploaded it (empty: the main admin); other teachers do not see it"}},"title":"The study library (library.php): PDFs of books, notes and question banks the teachers upload."},
  [[{"id":1}, {"name":"primary","unique":true}]]);

// site_notices: The notice board (notices.php): notices, events, holidays and exam dates.
table('site_notices', {"bsonType":"object","required":["_id","id","kind","title","body","event_date","event_time","place","audience","pinned","author","created_at","owner"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"string"},"kind":{"bsonType":"string","description":"notice, event, holiday or exam"},"title":{"bsonType":"string"},"body":{"bsonType":"string"},"event_date":{"bsonType":"string","description":"The day of the event (YYYY-MM-DD), or empty"},"event_time":{"bsonType":"string"},"place":{"bsonType":"string"},"audience":{"bsonType":"string","description":"all (everyone) or students (signed-in students only)"},"pinned":{"bsonType":"int","description":"1 = shown first"},"author":{"bsonType":"string"},"created_at":{"bsonType":"date"},"owner":{"bsonType":"string","description":"The email of the teacher who wrote it (empty: the main admin); only they and the admins change it"}},"title":"The notice board (notices.php): notices, events, holidays and exam dates."},
  [[{"id":1}, {"name":"primary","unique":true}]]);

// site_inbox: Messages from the teachers to students (My account → Messages, and by email).
table('site_inbox', {"bsonType":"object","required":["_id","id","created_at","sender","to_kind","to_value","subject","body","emailed","owner"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"string"},"created_at":{"bsonType":"date"},"sender":{"bsonType":"string"},"to_kind":{"bsonType":"string","description":"all, class, group or student"},"to_value":{"bsonType":"string","description":"The class (\"9\" or \"9|A\"), the group id or the student's email"},"subject":{"bsonType":"string"},"body":{"bsonType":"string"},"emailed":{"bsonType":"long","description":"How many students it was emailed to"},"owner":{"bsonType":"string","description":"The email of the teacher who sent it (empty: the main admin); other teachers do not see it"}},"title":"Messages from the teachers to students (My account → Messages, and by email)."},
  [[{"id":1}, {"name":"primary","unique":true}]]);

// site_inbox_read: Which student has opened which message.
table('site_inbox_read', {"bsonType":"object","required":["_id","message_id","email","read_at"],"properties":{"_id":{"description":"The row's primary key (message_id, email)"},"message_id":{"bsonType":"string","description":"site_inbox.id"},"email":{"bsonType":"string","description":"site_students.email"},"read_at":{"bsonType":"date"}},"title":"Which student has opened which message."},
  [[{"message_id":1,"email":1}, {"name":"primary","unique":true}]]);

// site_exam_share: Exam sharing (Exam Vault): each exam's share code and the admin's lock.
table('site_exam_share', {"bsonType":"object","required":["_id","exam_id","locked","code_hash","updated_at","updated_by"],"properties":{"_id":{"description":"The row's primary key (exam_id)"},"exam_id":{"bsonType":"long","description":"site_exams.id"},"locked":{"bsonType":"int","description":"1 = locked by the admin: nobody but its owner and the admins can open it"},"code_hash":{"bsonType":"string","description":"The share code, hashed (empty: none); a teacher who types it may read the exam"},"updated_at":{"bsonType":"date"},"updated_by":{"bsonType":"string","description":"Who changed it last"}},"title":"Exam sharing (Exam Vault): each exam's share code and the admin's lock."},
  [[{"exam_id":1}, {"name":"primary","unique":true}]]);

// site_exam_access: Which teacher asked for, or may read, another person's exam (Exam Vault → Shared exams).
table('site_exam_access', {"bsonType":"object","required":["_id","exam_id","email","status","how","note","asked_at","decided_by"],"properties":{"_id":{"description":"The row's primary key (exam_id, email)"},"exam_id":{"bsonType":"long","description":"site_exams.id"},"email":{"bsonType":"string","description":"site_staff.email of the teacher"},"status":{"bsonType":"string","description":"pending (asked), open (may read it) or refused"},"how":{"bsonType":"string","description":"asked, code (typed the share code) or given (opened by its owner or an admin)"},"note":{"bsonType":"string","description":"Why they asked"},"asked_at":{"bsonType":"date"},"decided_at":{"bsonType":["date","null"]},"decided_by":{"bsonType":"string","description":"Who said yes or no"}},"title":"Which teacher asked for, or may read, another person's exam (Exam Vault → Shared exams)."},
  [[{"exam_id":1,"email":1}, {"name":"primary","unique":true}],
   [{"email":1}, {"name":"site_exam_access_email"}]]);

// site_earnings: Teacher earnings: the teacher's share of each paid exam fee (and the share taken back when a fee is given back).
table('site_earnings', {"bsonType":"object","required":["_id","order_id","kind","email","exam_id","student","student_name","paid_paise","percent","share_paise","earned_at","created_at"],"properties":{"_id":{"description":"The row's primary key (order_id, kind)"},"order_id":{"bsonType":"string","description":"site_orders.id of the exam fee"},"kind":{"bsonType":"string","description":"earn (the share) or back (taken back: the fee was given back)"},"email":{"bsonType":"string","description":"The teacher who made the exam (empty: the main admin's exam, no share)"},"exam_id":{"bsonType":"long","description":"site_exams.id"},"student":{"bsonType":"string","description":"The student's email"},"student_name":{"bsonType":"string"},"paid_paise":{"bsonType":"long","description":"The fee, in paise"},"percent":{"bsonType":"long","description":"The teacher's share then, in %"},"share_paise":{"bsonType":"long","description":"The teacher's share, in paise (negative: taken back)"},"earned_at":{"bsonType":"date","description":"When the fee was approved"},"created_at":{"bsonType":"date"}},"title":"Teacher earnings: the teacher's share of each paid exam fee (and the share taken back when a fee is given back)."},
  [[{"order_id":1,"kind":1}, {"name":"primary","unique":true}],
   [{"email":1,"earned_at":1}, {"name":"site_earnings_email"}]]);

// site_payouts: Payouts the teachers ask for from their earnings (Admin → Teacher earnings).
table('site_payouts', {"bsonType":"object","required":["_id","id","email","amount_paise","method","upi","account_name","account_number","ifsc","bank","status","note","admin_note","reference","requested_at","decided_by"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"string","description":"Payout id"},"email":{"bsonType":"string","description":"site_staff.email"},"amount_paise":{"bsonType":"long","description":"Amount in paise"},"method":{"bsonType":"string","description":"upi or bank"},"upi":{"bsonType":"string"},"account_name":{"bsonType":"string"},"account_number":{"bsonType":"string"},"ifsc":{"bsonType":"string"},"bank":{"bsonType":"string"},"status":{"bsonType":"string","description":"requested, approved (left the wallet), paid, rejected (back in the wallet) or cancelled"},"note":{"bsonType":"string"},"admin_note":{"bsonType":"string","description":"The admin's note for the teacher"},"reference":{"bsonType":"string","description":"The UTR or reference number of the money the admin sent"},"requested_at":{"bsonType":"date"},"decided_at":{"bsonType":["date","null"]},"decided_by":{"bsonType":"string"},"paid_at":{"bsonType":["date","null"]}},"title":"Payouts the teachers ask for from their earnings (Admin → Teacher earnings)."},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"email":1}, {"name":"site_payouts_email"}],
   [{"status":1}, {"name":"site_payouts_status"}]]);

// tm_teacher_profiles
table('tm_teacher_profiles', {"bsonType":"object","required":["_id","id","name","email","status","created_at","updated_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"external_user_id":{"bsonType":["string","null"]},"name":{"bsonType":"string"},"email":{"bsonType":"string"},"phone":{"bsonType":["string","null"]},"subject":{"bsonType":["string","null"]},"password_hash":{"bsonType":["string","null"],"description":"standalone sign-in only; NULL when the portal signs teachers in"},"status":{"bsonType":"string","description":"(one of: pending, active, suspended)"},"approved_by":{"bsonType":["string","null"]},"approved_at":{"bsonType":["date","null"]},"last_login_at":{"bsonType":["date","null"]},"created_at":{"bsonType":"date"},"updated_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"email":1}, {"name":"uq_tm_teacher_email","unique":true}],
   [{"external_user_id":1}, {"name":"uq_tm_teacher_external","unique":true,"partialFilterExpression":{"external_user_id":{"$type":"string"}}}],
   [{"status":1,"created_at":1}, {"name":"ix_tm_teacher_status"}]]);

// tm_students
table('tm_students', {"bsonType":"object","required":["_id","id","name","email","status","registered_at","updated_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"external_user_id":{"bsonType":["string","null"]},"name":{"bsonType":"string"},"email":{"bsonType":"string"},"password_hash":{"bsonType":["string","null"],"description":"standalone (development) sign-in only"},"status":{"bsonType":"string","description":"(one of: active, blocked)"},"registered_at":{"bsonType":"date"},"updated_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"email":1}, {"name":"uq_tm_student_email","unique":true}],
   [{"external_user_id":1}, {"name":"uq_tm_student_external","unique":true,"partialFilterExpression":{"external_user_id":{"$type":"string"}}}]]);

// tm_question_banks
table('tm_question_banks', {"bsonType":"object","required":["_id","id","teacher_id","title","status","created_at","updated_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"teacher_id":{"bsonType":"long"},"title":{"bsonType":"string"},"subject":{"bsonType":["string","null"]},"class_level":{"bsonType":["string","null"]},"description":{"bsonType":["string","null"]},"status":{"bsonType":"string","description":"(one of: active, archived)"},"created_at":{"bsonType":"date"},"updated_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"teacher_id":1}, {"name":"ix_tm_bank_teacher"}],
   [{"teacher_id":1,"status":1,"updated_at":1}, {"name":"ix_tm_bank_teacher_status"}],
   [{"subject":1,"class_level":1}, {"name":"ix_tm_bank_subject"}]]);

// tm_questions
table('tm_questions', {"bsonType":"object","required":["_id","id","bank_id","teacher_id","qtype","question_text","correct_answer","marks","difficulty","status","content_hash","created_at","updated_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"bank_id":{"bsonType":"long"},"teacher_id":{"bsonType":"long","description":"owner = the teacher who uploaded it"},"qtype":{"bsonType":"string","description":"(one of: mcq, true_false, short_answer)"},"question_text":{"bsonType":"string"},"options_json":{"bsonType":["string","null"],"description":"JSON array of option texts (mcq, true_false)"},"correct_answer":{"bsonType":"string"},"explanation":{"bsonType":["string","null"]},"marks":{"bsonType":"decimal"},"difficulty":{"bsonType":"string","description":"(one of: easy, medium, hard)"},"status":{"bsonType":"string","description":"(one of: pending, approved, rejected)"},"review_note":{"bsonType":["string","null"]},"reviewed_by":{"bsonType":["string","null"]},"reviewed_at":{"bsonType":["date","null"]},"content_hash":{"bsonType":"string","description":"sha256 of the normalised question: stops the same question twice in one bank"},"deleted_at":{"bsonType":["date","null"]},"created_at":{"bsonType":"date"},"updated_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"bank_id":1,"content_hash":1}, {"name":"uq_tm_question_hash","unique":true}],
   [{"teacher_id":1}, {"name":"ix_tm_question_teacher"}],
   [{"status":1,"created_at":1}, {"name":"ix_tm_question_status"}],
   [{"bank_id":1,"deleted_at":1,"status":1}, {"name":"ix_tm_question_bank_list"}],
   [{"difficulty":1}, {"name":"ix_tm_question_difficulty"}]]);

// tm_access_requests
table('tm_access_requests', {"bsonType":"object","required":["_id","id","bank_id","requester_teacher_id","owner_teacher_id","want_view","want_use","want_edit","want_download","status","created_at","updated_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"bank_id":{"bsonType":"long"},"requester_teacher_id":{"bsonType":"long"},"owner_teacher_id":{"bsonType":"long"},"want_view":{"bsonType":"int"},"want_use":{"bsonType":"int"},"want_edit":{"bsonType":"int"},"want_download":{"bsonType":"int"},"duration_days":{"bsonType":["long","null"],"description":"NULL = permanent"},"message":{"bsonType":["string","null"]},"status":{"bsonType":"string","description":"(one of: pending, approved, rejected, cancelled)"},"pending_guard":{"bsonType":["int","null"]},"decided_by_type":{"bsonType":["string","null"],"description":"(one of: owner, admin)"},"decided_by":{"bsonType":["string","null"]},"decided_at":{"bsonType":["date","null"]},"decision_note":{"bsonType":["string","null"]},"created_at":{"bsonType":"date"},"updated_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"bank_id":1,"requester_teacher_id":1,"pending_guard":1}, {"name":"uq_tm_request_pending","unique":true,"partialFilterExpression":{"pending_guard":{"$type":"int"}}}],
   [{"owner_teacher_id":1,"status":1}, {"name":"ix_tm_request_owner"}],
   [{"requester_teacher_id":1,"status":1}, {"name":"ix_tm_request_requester"}],
   [{"status":1,"created_at":1}, {"name":"ix_tm_request_status"}]]);

// tm_question_permissions
table('tm_question_permissions', {"bsonType":"object","required":["_id","id","bank_id","grantee_teacher_id","can_view","can_use_in_exam","can_edit","can_download","granted_by_type","granted_by","starts_at","created_at","updated_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"bank_id":{"bsonType":"long"},"grantee_teacher_id":{"bsonType":"long"},"can_view":{"bsonType":"int"},"can_use_in_exam":{"bsonType":"int"},"can_edit":{"bsonType":"int"},"can_download":{"bsonType":"int"},"granted_by_type":{"bsonType":"string","description":"(one of: owner, admin)"},"granted_by":{"bsonType":"string"},"request_id":{"bsonType":["long","null"]},"starts_at":{"bsonType":"date"},"expires_at":{"bsonType":["date","null"],"description":"NULL = permanent"},"revoked_at":{"bsonType":["date","null"]},"revoked_by":{"bsonType":["string","null"]},"revoke_reason":{"bsonType":["string","null"]},"created_at":{"bsonType":"date"},"updated_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"bank_id":1,"grantee_teacher_id":1}, {"name":"uq_tm_permission","unique":true}],
   [{"grantee_teacher_id":1}, {"name":"ix_tm_permission_grantee"}],
   [{"expires_at":1,"revoked_at":1}, {"name":"ix_tm_permission_expiry"}]]);

// tm_question_locks
table('tm_question_locks', {"bsonType":"object","required":["_id","id","target_type","target_id","locked_by","locked_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"target_type":{"bsonType":"string","description":"(one of: bank, exam, teacher)"},"target_id":{"bsonType":"long"},"reason":{"bsonType":["string","null"]},"locked_by":{"bsonType":"string"},"locked_at":{"bsonType":"date"},"unlocked_by":{"bsonType":["string","null"]},"unlocked_at":{"bsonType":["date","null"]},"active_guard":{"bsonType":["int","null"]}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"target_type":1,"target_id":1,"active_guard":1}, {"name":"uq_tm_lock_active","unique":true,"partialFilterExpression":{"active_guard":{"$type":"int"}}}],
   [{"target_type":1,"target_id":1,"locked_at":1}, {"name":"ix_tm_lock_target"}]]);

// tm_teacher_exams
table('tm_teacher_exams', {"bsonType":"object","required":["_id","id","teacher_id","title","price_paise","duration_minutes","visibility","status","created_at","updated_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"teacher_id":{"bsonType":"long"},"title":{"bsonType":"string"},"description":{"bsonType":["string","null"]},"subject":{"bsonType":["string","null"]},"class_level":{"bsonType":["string","null"]},"price_paise":{"bsonType":"long"},"duration_minutes":{"bsonType":"long"},"visibility":{"bsonType":"string","description":"(one of: private, published)"},"status":{"bsonType":"string","description":"(one of: draft, pending, approved, rejected)"},"review_note":{"bsonType":["string","null"]},"reviewed_by":{"bsonType":["string","null"]},"reviewed_at":{"bsonType":["date","null"]},"deleted_at":{"bsonType":["date","null"]},"created_at":{"bsonType":"date"},"updated_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"teacher_id":1}, {"name":"ix_tm_exam_teacher"}],
   [{"status":1,"visibility":1,"deleted_at":1}, {"name":"ix_tm_exam_status"}]]);

// tm_exam_questions
table('tm_exam_questions', {"bsonType":"object","required":["_id","exam_id","question_id","position","added_at"],"properties":{"_id":{"description":"The row's primary key (exam_id, question_id)"},"exam_id":{"bsonType":"long"},"question_id":{"bsonType":"long"},"position":{"bsonType":"long"},"added_at":{"bsonType":"date"}}},
  [[{"exam_id":1,"question_id":1}, {"name":"primary","unique":true}],
   [{"question_id":1}, {"name":"ix_tm_examq_question"}]]);

// tm_exam_payments
table('tm_exam_payments', {"bsonType":"object","required":["_id","id","exam_id","student_id","teacher_id","amount_paise","currency","provider","provider_order_id","status","refunded_paise","created_at","updated_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"exam_id":{"bsonType":"long"},"student_id":{"bsonType":"long"},"teacher_id":{"bsonType":"long","description":"owner of the exam when the payment was made"},"amount_paise":{"bsonType":"long"},"currency":{"bsonType":"string"},"provider":{"bsonType":"string","description":"(one of: upi, razorpay, phonepe, mock)"},"provider_order_id":{"bsonType":"string"},"provider_payment_id":{"bsonType":["string","null"]},"utr":{"bsonType":["string","null"],"description":"UPI transaction reference typed by the student"},"status":{"bsonType":"string","description":"(one of: created, pending_verification, success, failed, refunded)"},"failure_reason":{"bsonType":["string","null"]},"verified_by":{"bsonType":["string","null"]},"verified_at":{"bsonType":["date","null"]},"refunded_paise":{"bsonType":"long"},"refunded_at":{"bsonType":["date","null"]},"created_at":{"bsonType":"date"},"updated_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"provider":1,"provider_order_id":1}, {"name":"uq_tm_payment_order","unique":true}],
   [{"provider":1,"provider_payment_id":1}, {"name":"uq_tm_payment_gateway_id","unique":true,"partialFilterExpression":{"provider_payment_id":{"$type":"string"}}}],
   [{"utr":1}, {"name":"uq_tm_payment_utr","unique":true,"partialFilterExpression":{"utr":{"$type":"string"}}}],
   [{"exam_id":1,"student_id":1,"status":1}, {"name":"ix_tm_payment_exam_student"}],
   [{"teacher_id":1,"status":1}, {"name":"ix_tm_payment_teacher"}],
   [{"status":1,"created_at":1}, {"name":"ix_tm_payment_status_time"}],
   [{"student_id":1,"created_at":1}, {"name":"ix_tm_payment_student"}]]);

// tm_exam_attempts
table('tm_exam_attempts', {"bsonType":"object","required":["_id","id","exam_id","student_id","question_ids_json","started_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"exam_id":{"bsonType":"long"},"student_id":{"bsonType":"long"},"payment_id":{"bsonType":["long","null"]},"question_ids_json":{"bsonType":"string"},"answers_json":{"bsonType":["string","null"]},"score":{"bsonType":["decimal","null"]},"total":{"bsonType":["decimal","null"]},"started_at":{"bsonType":"date"},"submitted_at":{"bsonType":["date","null"]}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"exam_id":1}, {"name":"ix_tm_attempt_exam"}],
   [{"student_id":1}, {"name":"ix_tm_attempt_student"}],
   [{"exam_id":1,"submitted_at":1}, {"name":"ix_tm_attempt_exam_time"}]]);

// tm_commission_settings
table('tm_commission_settings', {"bsonType":"object","required":["_id","id","scope","scope_id","created_by","created_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"scope":{"bsonType":"string","description":"(one of: global, teacher, exam)"},"scope_id":{"bsonType":"long"},"teacher_bp":{"bsonType":["long","null"],"description":"teacher share in basis points (3000 = 30 %)"},"default_price_paise":{"bsonType":["long","null"]},"min_withdrawal_paise":{"bsonType":["long","null"]},"is_current":{"bsonType":["int","null"]},"note":{"bsonType":["string","null"]},"created_by":{"bsonType":"string"},"created_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"scope":1,"scope_id":1,"is_current":1}, {"name":"uq_tm_setting_current","unique":true,"partialFilterExpression":{"is_current":{"$type":"int"}}}]]);

// tm_teacher_commissions
table('tm_teacher_commissions', {"bsonType":"object","required":["_id","id","payment_id","teacher_id","exam_id","kind","gross_paise","teacher_bp","teacher_paise","platform_paise","created_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"payment_id":{"bsonType":"long"},"teacher_id":{"bsonType":"long"},"exam_id":{"bsonType":"long"},"kind":{"bsonType":"string","description":"(one of: credit, reversal)"},"gross_paise":{"bsonType":"long","description":"student payment (or refunded part, negative for a reversal)"},"teacher_bp":{"bsonType":"long"},"teacher_paise":{"bsonType":"long"},"platform_paise":{"bsonType":"long"},"wallet_txn_id":{"bsonType":["long","null"]},"created_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"payment_id":1,"kind":1}, {"name":"uq_tm_commission_once","unique":true}],
   [{"teacher_id":1,"created_at":1}, {"name":"ix_tm_commission_teacher"}],
   [{"exam_id":1}, {"name":"ix_tm_commission_exam"}],
   [{"created_at":1}, {"name":"ix_tm_commission_time"}]]);

// tm_wallets
table('tm_wallets', {"bsonType":"object","required":["_id","id","teacher_id","balance_paise","reserved_paise","total_earned_paise","total_withdrawn_paise","total_adjusted_paise","version","created_at","updated_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"teacher_id":{"bsonType":"long"},"balance_paise":{"bsonType":"long"},"reserved_paise":{"bsonType":"long"},"total_earned_paise":{"bsonType":"long"},"total_withdrawn_paise":{"bsonType":"long"},"total_adjusted_paise":{"bsonType":"long"},"version":{"bsonType":"long"},"created_at":{"bsonType":"date"},"updated_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"teacher_id":1}, {"name":"uq_tm_wallet_teacher","unique":true}]]);

// tm_wallet_transactions
table('tm_wallet_transactions', {"bsonType":"object","required":["_id","id","wallet_id","teacher_id","txn_type","balance_change","reserved_change","balance_after","reserved_after","reference_type","reference_id","idempotency_key","description","created_by","created_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"wallet_id":{"bsonType":"long"},"teacher_id":{"bsonType":"long"},"txn_type":{"bsonType":"string","description":"(one of: commission, commission_reversal, withdrawal_hold, withdrawal_release, withdrawal_payout, adjustment)"},"balance_change":{"bsonType":"long"},"reserved_change":{"bsonType":"long"},"balance_after":{"bsonType":"long"},"reserved_after":{"bsonType":"long"},"reference_type":{"bsonType":"string"},"reference_id":{"bsonType":"long"},"idempotency_key":{"bsonType":"string"},"description":{"bsonType":"string"},"created_by":{"bsonType":"string"},"created_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"idempotency_key":1}, {"name":"uq_tm_wallet_txn_once","unique":true}],
   [{"wallet_id":1,"id":1}, {"name":"ix_tm_wallet_txn_wallet"}],
   [{"reference_type":1,"reference_id":1}, {"name":"ix_tm_wallet_txn_ref"}],
   [{"teacher_id":1,"created_at":1}, {"name":"ix_tm_wallet_txn_teacher"}],
   [{"txn_type":1,"created_at":1}, {"name":"ix_tm_wallet_txn_type"}]]);

// tm_wallet_ledger
table('tm_wallet_ledger', {"bsonType":"object","required":["_id","id","txn_id","account","direction","amount_paise","created_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"txn_id":{"bsonType":"long"},"account":{"bsonType":"string"},"teacher_id":{"bsonType":["long","null"]},"direction":{"bsonType":"string","description":"(one of: debit, credit)"},"amount_paise":{"bsonType":"long"},"created_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"txn_id":1}, {"name":"ix_tm_ledger_txn"}],
   [{"account":1}, {"name":"ix_tm_ledger_account"}],
   [{"teacher_id":1,"account":1}, {"name":"ix_tm_ledger_teacher"}]]);

// tm_payout_accounts
table('tm_payout_accounts', {"bsonType":"object","required":["_id","id","teacher_id","method","is_default","status","created_at","updated_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"teacher_id":{"bsonType":"long"},"method":{"bsonType":"string","description":"(one of: upi, bank)"},"label":{"bsonType":["string","null"]},"upi_id":{"bsonType":["string","null"]},"account_holder":{"bsonType":["string","null"]},"account_number_enc":{"bsonType":["string","null"]},"account_last4":{"bsonType":["string","null"]},"ifsc":{"bsonType":["string","null"]},"bank_name":{"bsonType":["string","null"]},"is_default":{"bsonType":"int"},"status":{"bsonType":"string","description":"(one of: active, removed)"},"provider_fund_account_id":{"bsonType":["string","null"]},"created_at":{"bsonType":"date"},"updated_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"teacher_id":1,"status":1}, {"name":"ix_tm_payout_account_teacher"}]]);

// tm_withdrawal_requests
table('tm_withdrawal_requests', {"bsonType":"object","required":["_id","id","teacher_id","wallet_id","payout_account_id","amount_paise","method","account_snapshot","status","idempotency_key","created_at","updated_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"teacher_id":{"bsonType":"long"},"wallet_id":{"bsonType":"long"},"payout_account_id":{"bsonType":"long"},"amount_paise":{"bsonType":"long"},"method":{"bsonType":"string","description":"(one of: upi, bank)"},"account_snapshot":{"bsonType":"string","description":"masked copy of the payout details at request time"},"status":{"bsonType":"string","description":"(one of: pending, approved, processing, paid, rejected, cancelled, failed)"},"teacher_note":{"bsonType":["string","null"]},"admin_note":{"bsonType":["string","null"]},"decided_by":{"bsonType":["string","null"]},"decided_at":{"bsonType":["date","null"]},"reference_id":{"bsonType":["string","null"],"description":"UTR / bank reference of the transfer"},"paid_at":{"bsonType":["date","null"]},"idempotency_key":{"bsonType":"string"},"created_at":{"bsonType":"date"},"updated_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"idempotency_key":1}, {"name":"uq_tm_withdrawal_once","unique":true}],
   [{"teacher_id":1,"status":1}, {"name":"ix_tm_withdrawal_teacher"}],
   [{"status":1,"created_at":1}, {"name":"ix_tm_withdrawal_status"}]]);

// tm_payout_transactions
table('tm_payout_transactions', {"bsonType":"object","required":["_id","id","withdrawal_id","provider","amount_paise","status","operator","created_at","updated_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"withdrawal_id":{"bsonType":"long"},"provider":{"bsonType":"string","description":"(one of: manual, mock, razorpayx)"},"provider_payout_id":{"bsonType":["string","null"]},"amount_paise":{"bsonType":"long"},"status":{"bsonType":"string","description":"(one of: initiated, processing, success, failed)"},"reference_id":{"bsonType":["string","null"]},"operator":{"bsonType":"string"},"confirmed_by":{"bsonType":["string","null"]},"failure_reason":{"bsonType":["string","null"]},"response_excerpt":{"bsonType":["string","null"]},"created_at":{"bsonType":"date"},"updated_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"provider":1,"provider_payout_id":1}, {"name":"uq_tm_payout_provider_id","unique":true,"partialFilterExpression":{"provider_payout_id":{"$type":"string"}}}],
   [{"withdrawal_id":1}, {"name":"ix_tm_payout_withdrawal"}],
   [{"status":1,"created_at":1}, {"name":"ix_tm_payout_status"}]]);

// tm_admin_audit_logs
table('tm_admin_audit_logs', {"bsonType":"object","required":["_id","id","actor_type","actor_id","action","target_type","target_id","prev_hash","entry_hash","created_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"actor_type":{"bsonType":"string","description":"(one of: admin, teacher, student, system, service)"},"actor_id":{"bsonType":"string"},"action":{"bsonType":"string"},"target_type":{"bsonType":"string"},"target_id":{"bsonType":"string"},"details":{"bsonType":["string","null"]},"ip":{"bsonType":["string","null"]},"user_agent":{"bsonType":["string","null"]},"prev_hash":{"bsonType":"string"},"entry_hash":{"bsonType":"string"},"created_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"action":1}, {"name":"ix_tm_audit_action"}],
   [{"target_type":1,"target_id":1}, {"name":"ix_tm_audit_target"}],
   [{"actor_type":1,"actor_id":1}, {"name":"ix_tm_audit_actor"}],
   [{"created_at":1}, {"name":"ix_tm_audit_time"}]]);

// tm_notifications
table('tm_notifications', {"bsonType":"object","required":["_id","id","recipient_type","recipient_id","title","created_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"recipient_type":{"bsonType":"string","description":"(one of: admin, teacher)"},"recipient_id":{"bsonType":"long"},"title":{"bsonType":"string"},"body":{"bsonType":["string","null"]},"link":{"bsonType":["string","null"]},"read_at":{"bsonType":["date","null"]},"created_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"recipient_type":1,"recipient_id":1,"read_at":1}, {"name":"ix_tm_notification_recipient"}],
   [{"created_at":1}, {"name":"ix_tm_notification_time"}]]);

// tm_webhook_events
table('tm_webhook_events', {"bsonType":"object","required":["_id","id","provider","event_id","event_type","payload_sha256","status","received_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"provider":{"bsonType":"string"},"event_id":{"bsonType":"string"},"event_type":{"bsonType":"string"},"payload_sha256":{"bsonType":"string"},"status":{"bsonType":"string","description":"(one of: processed, ignored, error)"},"error":{"bsonType":["string","null"]},"received_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"provider":1,"event_id":1}, {"name":"uq_tm_webhook_once","unique":true}]]);

// tm_rate_limits
table('tm_rate_limits', {"bsonType":"object","required":["_id","bucket","window_start","hits"],"properties":{"_id":{"description":"The row's primary key (bucket, window_start)"},"bucket":{"bsonType":"string"},"window_start":{"bsonType":"long"},"hits":{"bsonType":"long"}}},
  [[{"bucket":1,"window_start":1}, {"name":"primary","unique":true}],
   [{"window_start":1}, {"name":"ix_tm_rate_window"}]]);

// teacher_payment_details
table('teacher_payment_details', {"bsonType":"object","required":["_id","id","teacher_id","upi_id","upi_mobile","qr_file","qr_mime","account_holder","account_number","ifsc","bank_name","is_current","created_by","created_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"teacher_id":{"bsonType":"string"},"upi_id":{"bsonType":"string"},"upi_mobile":{"bsonType":"string"},"qr_file":{"bsonType":"string"},"qr_mime":{"bsonType":"string"},"account_holder":{"bsonType":"string"},"account_number":{"bsonType":"string"},"ifsc":{"bsonType":"string"},"bank_name":{"bsonType":"string"},"is_current":{"bsonType":"int"},"created_by":{"bsonType":"string"},"created_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"teacher_id":1,"is_current":1}, {"name":"tpd_teacher"}]]);

// teacher_withdrawal_requests
table('teacher_withdrawal_requests', {"bsonType":"object","required":["_id","id","teacher_id","teacher_name","amount_paise","method","details_id","teacher_note","status","reserve_state","wallet_ref","admin_remark","decided_by","created_at","updated_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"teacher_id":{"bsonType":"string"},"teacher_name":{"bsonType":"string"},"amount_paise":{"bsonType":"long"},"method":{"bsonType":"string"},"details_id":{"bsonType":"long"},"teacher_note":{"bsonType":"string"},"status":{"bsonType":"string"},"reserve_state":{"bsonType":"string"},"wallet_ref":{"bsonType":"string"},"active_key":{"bsonType":["string","null"]},"admin_remark":{"bsonType":"string"},"decided_by":{"bsonType":"string"},"decided_at":{"bsonType":["date","null"]},"paid_at":{"bsonType":["date","null"]},"created_at":{"bsonType":"date"},"updated_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"wallet_ref":1}, {"name":"twr_wallet_ref","unique":true}],
   [{"active_key":1}, {"name":"twr_active","unique":true,"partialFilterExpression":{"active_key":{"$type":"string"}}}],
   [{"teacher_id":1,"created_at":1}, {"name":"twr_teacher"}],
   [{"status":1}, {"name":"twr_status"}]]);

// teacher_withdrawal_history
table('teacher_withdrawal_history', {"bsonType":"object","required":["_id","id","teacher_id","actor","actor_role","action","from_status","to_status","note","notified","ip","created_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"request_id":{"bsonType":["long","null"]},"teacher_id":{"bsonType":"string"},"actor":{"bsonType":"string"},"actor_role":{"bsonType":"string"},"action":{"bsonType":"string"},"from_status":{"bsonType":"string"},"to_status":{"bsonType":"string"},"note":{"bsonType":"string"},"notified":{"bsonType":"int"},"ip":{"bsonType":"string"},"created_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"request_id":1}, {"name":"twh_request"}],
   [{"teacher_id":1,"created_at":1}, {"name":"twh_teacher"}]]);

// teacher_payment_receipts
table('teacher_payment_receipts', {"bsonType":"object","required":["_id","id","request_id","teacher_id","reference","reference_key","amount_paise","method","paid_on","receipt_file","receipt_mime","admin_id","created_at"],"properties":{"_id":{"description":"The row's primary key (id)"},"id":{"bsonType":"long"},"request_id":{"bsonType":"long"},"teacher_id":{"bsonType":"string"},"reference":{"bsonType":"string"},"reference_key":{"bsonType":"string"},"amount_paise":{"bsonType":"long"},"method":{"bsonType":"string"},"paid_on":{"bsonType":"date"},"receipt_file":{"bsonType":"string"},"receipt_mime":{"bsonType":"string"},"admin_id":{"bsonType":"string"},"created_at":{"bsonType":"date"}}},
  [[{"id":1}, {"name":"primary","unique":true}],
   [{"request_id":1}, {"name":"tpr_request","unique":true}],
   [{"reference_key":1}, {"name":"tpr_reference","unique":true}],
   [{"teacher_id":1}, {"name":"tpr_teacher"}]]);

Object.keys(counts).forEach(name => print(name.padEnd(30) + sco.getCollection(name).countDocuments() + ' documents'));
print(problems === 0 ? 'Done: the database "studentcartonline" is ready.' : 'Done, with ' + problems + ' problem(s): see above.');
// End of file (collections only).
