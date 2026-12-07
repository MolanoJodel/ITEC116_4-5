-- ClassTrack schema. The app runs this automatically on first use; it can also
-- be imported in phpMyAdmin. Re-running it is safe: nothing is dropped or
-- overwritten. Demo credentials are for local testing only.
CREATE DATABASE IF NOT EXISTS student_monitor CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE student_monitor;

CREATE TABLE IF NOT EXISTS users (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(32) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role ENUM('admin','teacher','student') NOT NULL,
    display_name VARCHAR(120) NOT NULL,
    must_change TINYINT(1) NOT NULL DEFAULT 1,
    auth_version INT UNSIGNED NOT NULL DEFAULT 1,
    -- Second factor: a base32 TOTP secret, only in force once totp_enabled is 1.
    totp_secret VARCHAR(64) NULL,
    totp_enabled TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- A school year and semester. Every attendance record and grade belongs to one,
-- so past terms stay readable without mixing into the current one.
CREATE TABLE IF NOT EXISTS terms (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    school_year VARCHAR(9) NOT NULL,
    semester ENUM('1st','2nd','Summer') NOT NULL,
    is_active TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_term (school_year, semester),
    INDEX idx_term_active (is_active)
) ENGINE=InnoDB;

-- Subjects are a real list with units, so the overall mark can be a unit-weighted
-- GWA instead of a plain mean, and two spellings cannot become two subjects.
CREATE TABLE IF NOT EXISTS subjects (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(20) NOT NULL UNIQUE,
    title VARCHAR(100) NOT NULL,
    units DECIMAL(3,1) NOT NULL DEFAULT 3.0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_units CHECK (units > 0 AND units <= 12)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS students (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    user_id INT UNSIGNED NOT NULL UNIQUE,
    teacher_id INT UNSIGNED NOT NULL,
    student_number VARCHAR(32) NOT NULL UNIQUE,
    section VARCHAR(60) NOT NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE RESTRICT,
    INDEX idx_teacher_section (teacher_id, section)
) ENGINE=InnoDB;

-- Co-teachers. students.teacher_id names the adviser; this table says who else
-- may see and edit the student. The adviser always has a row here too.
CREATE TABLE IF NOT EXISTS student_teachers (
    student_id INT UNSIGNED NOT NULL,
    teacher_id INT UNSIGNED NOT NULL,
    is_adviser TINYINT(1) NOT NULL DEFAULT 0,
    added_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (student_id, teacher_id),
    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
    FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE RESTRICT,
    INDEX idx_st_teacher (teacher_id)
) ENGINE=InnoDB;

-- One row per student per date per subject. subject_id NULL is a whole-day
-- record; subject_key exists only so the unique key treats NULL as a value,
-- which a plain unique index would not.
CREATE TABLE IF NOT EXISTS attendance (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    term_id INT UNSIGNED NOT NULL,
    attendance_date DATE NOT NULL,
    subject_id INT UNSIGNED NULL,
    subject_key INT UNSIGNED AS (COALESCE(subject_id,0)) STORED,
    status ENUM('Present','Late','Absent','Excused') NOT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_attendance (student_id, attendance_date, subject_key),
    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE RESTRICT,
    FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE RESTRICT,
    FOREIGN KEY (term_id) REFERENCES terms(id) ON DELETE RESTRICT,
    INDEX idx_attendance_term (term_id, attendance_date)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS grades (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    subject_id INT UNSIGNED NOT NULL,
    term_id INT UNSIGNED NOT NULL,
    period ENUM('Prelim','Midterm','Final') NOT NULL,
    grade DECIMAL(5,2) NOT NULL CHECK (grade BETWEEN 0 AND 100),
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_grade (student_id, subject_id, period, term_id),
    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE RESTRICT,
    FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE RESTRICT,
    FOREIGN KEY (term_id) REFERENCES terms(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- Change history for attendance, grades and account actions.
CREATE TABLE IF NOT EXISTS record_audit (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NULL,
    student_label VARCHAR(160) NULL,
    record_type ENUM('attendance','grade','profile','password','import','teacher') NOT NULL,
    record_key VARCHAR(120) NOT NULL,
    old_value VARCHAR(120) NULL,
    new_value VARCHAR(120) NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_audit_student FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE SET NULL,
    INDEX idx_audit_student (student_id, created_at)
) ENGINE=InnoDB;

-- One-time codes that let a teacher create a colleague's teacher account.
-- Only the SHA-256 of the code is stored, so the table never holds a usable code.
CREATE TABLE IF NOT EXISTS teacher_invites (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code_hash CHAR(64) NOT NULL UNIQUE,
    created_by INT UNSIGNED NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    used_by INT UNSIGNED NULL,
    used_at DATETIME NULL,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
    FOREIGN KEY (used_by) REFERENCES users(id) ON DELETE RESTRICT,
    INDEX idx_invite_open (used_by, expires_at)
) ENGINE=InnoDB;

-- Offline password recovery: the administrator issues a single-use code and
-- hands it over the same way an invite code travels. Only its hash is stored.
CREATE TABLE IF NOT EXISTS password_resets (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code_hash CHAR(64) NOT NULL UNIQUE,
    user_id INT UNSIGNED NOT NULL,
    created_by INT UNSIGNED NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL,
    used_at DATETIME NULL,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE RESTRICT,
    INDEX idx_reset_user (user_id, used_at)
) ENGINE=InnoDB;

-- Installed schema version, so the app can apply later additions safely.
CREATE TABLE IF NOT EXISTS schema_meta (
    meta_key VARCHAR(32) PRIMARY KEY,
    meta_value VARCHAR(64) NOT NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS login_limits (
    limit_key CHAR(64) PRIMARY KEY,
    attempts INT UNSIGNED NOT NULL,
    window_start DATETIME NOT NULL
) ENGINE=InnoDB;

-- Default accounts: each must change its temporary password on first login.
-- The administrator exists only to issue teacher invite codes.
INSERT IGNORE INTO users (id,username,password_hash,role,display_name,must_change) VALUES
(1,'teacher','$2y$12$xnjLbn5srAfi3JLADg9aWuRIwik7POhrwR.wdDI.eyj2AI6HdP1Q2','teacher','Demo Teacher',1),
(2,'2026-001','$2y$12$642QnmzgtdpLnnpiq4d0fun5Wl/WeEEpJ5lFgJCPFxxjmsfqgEmju','student','Alex Reyes',1),
(3,'admin','$2y$12$UeaSS0C01D3NezUCGPJzpeKqlRkHBoQbVKCMxdOtxUldyjMn5uv3K','admin','System Administrator',1);
INSERT IGNORE INTO terms (id,school_year,semester,is_active) VALUES (1,'2026-2027','1st',1);
INSERT IGNORE INTO subjects (id,code,title,units) VALUES
(1,'ITEC 116','Systems Integration and Architecture 2',3.0),
(2,'ITEC 110','Web Development',3.0);
INSERT IGNORE INTO students (id,user_id,teacher_id,student_number,section) VALUES (1,2,1,'2026-001','BSIT 3-1');
INSERT IGNORE INTO student_teachers (student_id,teacher_id,is_adviser) VALUES (1,1,1);
-- Whole-day records: subject_id NULL means the whole day. Per-subject rows are
-- left to the teacher, so the seeded attendance rate stays easy to reason about.
INSERT IGNORE INTO attendance (student_id,term_id,attendance_date,subject_id,status) VALUES
(1,1,CURDATE()-INTERVAL 4 DAY,NULL,'Present'),(1,1,CURDATE()-INTERVAL 3 DAY,NULL,'Late'),
(1,1,CURDATE()-INTERVAL 2 DAY,NULL,'Absent'),(1,1,CURDATE()-INTERVAL 1 DAY,NULL,'Excused');
-- ITEC 116 has all three periods, so it shows a final weighted grade and remark.
INSERT IGNORE INTO grades (student_id,subject_id,term_id,period,grade) VALUES
(1,1,1,'Prelim',92.50),(1,1,1,'Midterm',94.00),(1,1,1,'Final',95.00),
(1,2,1,'Prelim',90.00);
