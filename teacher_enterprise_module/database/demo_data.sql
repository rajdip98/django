-- =====================================================================
-- Teacher Enterprise Module — DEMO DATA (optional, for trying the module)
-- =====================================================================
-- Import AFTER teacher_module_schema.sql, on a test or fresh install only.
-- Every demo account uses the password:  Demo-Pass-2026
--   teachers: demo.teacher1@example.test (Mathematics, active)
--             demo.teacher2@example.test (Science, active)
--             demo.teacher3@example.test (waiting for approval)
--   students: demo.student1@example.test, demo.student2@example.test
--             (standalone sign-in, auth.mode = 'standalone' only)
-- The admin is NOT created here: admins are set in config/config.php.
-- No payments, wallet entries or ledger rows are inserted: money only
-- ever enters the books through verified payments.
-- Remove later with:  DELETE FROM tm_teacher_profiles WHERE email LIKE 'demo.%@example.test'
-- (after deleting their banks, questions and exams), or simply re-install.
-- =====================================================================
SET NAMES utf8mb4;
START TRANSACTION;

INSERT INTO tm_teacher_profiles (name, email, subject, password_hash, status, approved_by, approved_at) VALUES ('Demo Teacher One', 'demo.teacher1@example.test', 'Mathematics', '$2y$10$W8vLc1S50JXNhBvP8oc1bOSc0g/dGI3XZC.XEf4qTl2hYACcNLmzm', 'active', 'system:demo', UTC_TIMESTAMP());
SET @t1 = LAST_INSERT_ID();
INSERT INTO tm_wallets (teacher_id) VALUES (@t1);
INSERT INTO tm_teacher_profiles (name, email, subject, password_hash, status, approved_by, approved_at) VALUES ('Demo Teacher Two', 'demo.teacher2@example.test', 'Science', '$2y$10$y2uaoIvRQxpwyWGdmKbazONMy4LMfFtUm0KlXS.RkzNLbXKJRDHc2', 'active', 'system:demo', UTC_TIMESTAMP());
SET @t2 = LAST_INSERT_ID();
INSERT INTO tm_wallets (teacher_id) VALUES (@t2);
INSERT INTO tm_teacher_profiles (name, email, subject, password_hash, status, approved_by, approved_at) VALUES ('Demo Teacher Three', 'demo.teacher3@example.test', 'English', '$2y$10$SnyLObP7hKYPWeuBZvvQDOX6THvnCR2U9I91MYkep13UpUC6c60bi', 'pending', NULL, NULL);
SET @t3 = LAST_INSERT_ID();
INSERT INTO tm_wallets (teacher_id) VALUES (@t3);

INSERT INTO tm_students (name, email, password_hash, status) VALUES ('Demo Student One', 'demo.student1@example.test', '$2y$10$LRs/PRQY80orXVqIQ.1BFuhK.jLt0/XvpZFFMi/Y7hSsE0WtjO6Sq', 'active');
INSERT INTO tm_students (name, email, password_hash, status) VALUES ('Demo Student Two', 'demo.student2@example.test', '$2y$10$AxNH7vEiuYeGNnaKFXAemuCLQLmIfNLrM0PkQpYycz/5YdUfej9da', 'active');

INSERT INTO tm_question_banks (teacher_id, title, subject, class_level, description) VALUES (@t1, 'Class 8 — Algebra basics', 'Mathematics', 'Class 8', 'Demo question bank');
SET @b1 = LAST_INSERT_ID();
INSERT INTO tm_questions (bank_id, teacher_id, qtype, question_text, options_json, correct_answer, explanation, marks, difficulty, status, reviewed_by, reviewed_at, content_hash) VALUES (@b1, @t1, 'mcq', 'What is the value of x if 2x + 3 = 11?', '["3","4","5","7"]', '4', 'Subtract 3 from both sides (2x = 8) and divide by 2.', 1.00, 'easy', 'approved', 'system:demo', UTC_TIMESTAMP(), '9238d5e549cb7a8c28d74e05fbaf608d330f942c7e9431e82821bbf3f635c743');
SET @b1q1 = LAST_INSERT_ID();
INSERT INTO tm_questions (bank_id, teacher_id, qtype, question_text, options_json, correct_answer, explanation, marks, difficulty, status, reviewed_by, reviewed_at, content_hash) VALUES (@b1, @t1, 'mcq', 'Which of these is a like term of 5ab?', '["5a","3ba","ab²","5b"]', '3ba', 'ba is the same as ab.', 1.00, 'easy', 'approved', 'system:demo', UTC_TIMESTAMP(), '5e5684c88da783809774bdcb0b02a7e4e7b6afc83f3dd25b4492c22cd3b66167');
SET @b1q2 = LAST_INSERT_ID();
INSERT INTO tm_questions (bank_id, teacher_id, qtype, question_text, options_json, correct_answer, explanation, marks, difficulty, status, reviewed_by, reviewed_at, content_hash) VALUES (@b1, @t1, 'true_false', 'The expression 3(x + 2) equals 3x + 6.', '["True","False"]', 'True', 'Multiply 3 into the bracket.', 1.00, 'easy', 'approved', 'system:demo', UTC_TIMESTAMP(), '2e0b65675fc4efce384064d5bf3b991fc406079d62723d4fd5cfaffe20a13fb8');
SET @b1q3 = LAST_INSERT_ID();
INSERT INTO tm_questions (bank_id, teacher_id, qtype, question_text, options_json, correct_answer, explanation, marks, difficulty, status, reviewed_by, reviewed_at, content_hash) VALUES (@b1, @t1, 'mcq', 'Simplify: 4y − 2y + y', '["y","2y","3y","7y"]', '3y', '4 − 2 + 1 = 3.', 1.00, 'easy', 'approved', 'system:demo', UTC_TIMESTAMP(), '60a41cf7ac1ac4712402560b215efcd7df57dadd099b4214d0924f2a33828db4');
SET @b1q4 = LAST_INSERT_ID();
INSERT INTO tm_questions (bank_id, teacher_id, qtype, question_text, options_json, correct_answer, explanation, marks, difficulty, status, reviewed_by, reviewed_at, content_hash) VALUES (@b1, @t1, 'short_answer', 'Write the coefficient of x in 7x − 9.', NULL, '7', NULL, 1.00, 'easy', 'approved', 'system:demo', UTC_TIMESTAMP(), '2dc5cbee8eeb6eca299aeac8a076769d9afd010d7e22bf5edb57a26e258fa787');
SET @b1q5 = LAST_INSERT_ID();

INSERT INTO tm_question_banks (teacher_id, title, subject, class_level, description) VALUES (@t1, 'Class 8 — Fractions (draft)', 'Mathematics', 'Class 8', 'Demo question bank');
SET @b2 = LAST_INSERT_ID();
INSERT INTO tm_questions (bank_id, teacher_id, qtype, question_text, options_json, correct_answer, explanation, marks, difficulty, status, reviewed_by, reviewed_at, content_hash) VALUES (@b2, @t1, 'mcq', 'What is 1/2 + 1/4?', '["2/6","3/4","1/8","2/4"]', '3/4', 'Use the common denominator 4.', 1.00, 'easy', 'pending', NULL, NULL, '7d7e6d61d7b035e17b6de9a85b011333a536fa547590c00c7232eff0c1d74d33');
SET @b2q1 = LAST_INSERT_ID();
INSERT INTO tm_questions (bank_id, teacher_id, qtype, question_text, options_json, correct_answer, explanation, marks, difficulty, status, reviewed_by, reviewed_at, content_hash) VALUES (@b2, @t1, 'true_false', '3/5 is greater than 2/3.', '["True","False"]', 'False', '9/15 is less than 10/15.', 1.00, 'easy', 'pending', NULL, NULL, 'a3a23d08abd48826ca94c7ce252d533411ef0b5dc00b45070bd4d82e21b5d3fb');
SET @b2q2 = LAST_INSERT_ID();

INSERT INTO tm_question_banks (teacher_id, title, subject, class_level, description) VALUES (@t2, 'Class 9 — Motion', 'Science', 'Class 9', 'Demo question bank');
SET @b3 = LAST_INSERT_ID();
INSERT INTO tm_questions (bank_id, teacher_id, qtype, question_text, options_json, correct_answer, explanation, marks, difficulty, status, reviewed_by, reviewed_at, content_hash) VALUES (@b3, @t2, 'mcq', 'What is the SI unit of speed?', '["km/h","m/s","m/s²","N"]', 'm/s', NULL, 1.00, 'easy', 'approved', 'system:demo', UTC_TIMESTAMP(), '2a59cefee4524e9616544de69a4bffc5838c9f270739d7a6f9b0b25229d4befa');
SET @b3q1 = LAST_INSERT_ID();
INSERT INTO tm_questions (bank_id, teacher_id, qtype, question_text, options_json, correct_answer, explanation, marks, difficulty, status, reviewed_by, reviewed_at, content_hash) VALUES (@b3, @t2, 'mcq', 'A car covers 100 m in 20 s. Its average speed is:', '["2 m/s","5 m/s","20 m/s","2000 m/s"]', '5 m/s', 'Speed = distance ÷ time = 100 ÷ 20.', 1.00, 'easy', 'approved', 'system:demo', UTC_TIMESTAMP(), '2b3954c45d89ff20e97a2f3992ec823413c396f938f1765d73a81ae765239d75');
SET @b3q2 = LAST_INSERT_ID();
INSERT INTO tm_questions (bank_id, teacher_id, qtype, question_text, options_json, correct_answer, explanation, marks, difficulty, status, reviewed_by, reviewed_at, content_hash) VALUES (@b3, @t2, 'true_false', 'Acceleration can be negative.', '["True","False"]', 'True', 'Slowing down is negative acceleration (retardation).', 1.00, 'easy', 'approved', 'system:demo', UTC_TIMESTAMP(), 'b0ce7a57944e4eabc090777f558d7ef106189861917ad0ad0374b7c59fd02154');
SET @b3q3 = LAST_INSERT_ID();
INSERT INTO tm_questions (bank_id, teacher_id, qtype, question_text, options_json, correct_answer, explanation, marks, difficulty, status, reviewed_by, reviewed_at, content_hash) VALUES (@b3, @t2, 'mcq', 'Which quantity has both size and direction?', '["Speed","Distance","Velocity","Time"]', 'Velocity', NULL, 1.00, 'easy', 'approved', 'system:demo', UTC_TIMESTAMP(), 'cac3ab068a6ca9afc898e935d79a9056895726c09e4380d5e738838dc5bf0729');
SET @b3q4 = LAST_INSERT_ID();

INSERT INTO tm_teacher_exams (teacher_id, title, description, subject, class_level, price_paise, duration_minutes, visibility, status, reviewed_by, reviewed_at) VALUES (@t1, 'Algebra practice test', 'Demo exam', 'Mathematics', 'Class 8', 1000, 20, 'published', 'approved', 'system:demo', UTC_TIMESTAMP());
SET @e1 = LAST_INSERT_ID();
INSERT INTO tm_exam_questions (exam_id, question_id, position) VALUES (@e1, @b1q1, 1);
INSERT INTO tm_exam_questions (exam_id, question_id, position) VALUES (@e1, @b1q2, 2);
INSERT INTO tm_exam_questions (exam_id, question_id, position) VALUES (@e1, @b1q3, 3);
INSERT INTO tm_exam_questions (exam_id, question_id, position) VALUES (@e1, @b1q4, 4);
INSERT INTO tm_exam_questions (exam_id, question_id, position) VALUES (@e1, @b1q5, 5);
INSERT INTO tm_teacher_exams (teacher_id, title, description, subject, class_level, price_paise, duration_minutes, visibility, status, reviewed_by, reviewed_at) VALUES (@t2, 'Motion — chapter test', 'Demo exam', 'Science', 'Class 9', 1000, 15, 'published', 'approved', 'system:demo', UTC_TIMESTAMP());
SET @e2 = LAST_INSERT_ID();
INSERT INTO tm_exam_questions (exam_id, question_id, position) VALUES (@e2, @b3q1, 1);
INSERT INTO tm_exam_questions (exam_id, question_id, position) VALUES (@e2, @b3q2, 2);
INSERT INTO tm_exam_questions (exam_id, question_id, position) VALUES (@e2, @b3q3, 3);
INSERT INTO tm_exam_questions (exam_id, question_id, position) VALUES (@e2, @b3q4, 4);
INSERT INTO tm_teacher_exams (teacher_id, title, description, subject, class_level, price_paise, duration_minutes, visibility, status, reviewed_by, reviewed_at) VALUES (@t1, 'Free warm-up quiz', 'Demo exam', 'Mathematics', 'Class 8', 0, 10, 'published', 'approved', 'system:demo', UTC_TIMESTAMP());
SET @e3 = LAST_INSERT_ID();
INSERT INTO tm_exam_questions (exam_id, question_id, position) VALUES (@e3, @b1q1, 1);
INSERT INTO tm_exam_questions (exam_id, question_id, position) VALUES (@e3, @b1q2, 2);
INSERT INTO tm_teacher_exams (teacher_id, title, description, subject, class_level, price_paise, duration_minutes, visibility, status, reviewed_by, reviewed_at) VALUES (@t2, 'Motion — revision (draft)', 'Demo exam', 'Science', 'Class 9', 1500, 20, 'private', 'draft', NULL, NULL);
SET @e4 = LAST_INSERT_ID();
INSERT INTO tm_exam_questions (exam_id, question_id, position) VALUES (@e4, @b3q1, 1);
INSERT INTO tm_exam_questions (exam_id, question_id, position) VALUES (@e4, @b3q2, 2);

-- Teacher Two asks Teacher One for the algebra bank (waiting for an answer).
INSERT INTO tm_access_requests (bank_id, requester_teacher_id, owner_teacher_id, want_view, want_use, duration_days, message) VALUES (@b1, @t2, @t1, 1, 1, 30, 'I would like to use these in my bridge course.');
INSERT INTO tm_notifications (recipient_type, recipient_id, title, body, link) VALUES ('teacher', @t1, 'Access request', 'Demo Teacher Two asks for "Class 8 — Algebra basics" (view, use in exams).', 'teacher/access-requests.php');

COMMIT;
