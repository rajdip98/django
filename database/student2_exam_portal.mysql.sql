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
  PRIMARY KEY (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
  created_at DATETIME NOT NULL,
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
