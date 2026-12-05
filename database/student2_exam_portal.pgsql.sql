-- Student Cart Online: the website's database "student2_exam_portal" (html_site/site-db.php).
-- Made by db_schema('pgsql'): change the tables there, then write this file again.
-- PostgreSQL: psql -d student2_exam_portal -f student2_exam_portal.pgsql.sql
-- (The website makes these tables by itself the first time it connects: importing is optional.)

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
  PRIMARY KEY (email)
);

CREATE TABLE IF NOT EXISTS site_exams (
  id INTEGER NOT NULL,
  title VARCHAR(200) NOT NULL,
  subject VARCHAR(100) NOT NULL,
  class_level VARCHAR(40) NOT NULL,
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
