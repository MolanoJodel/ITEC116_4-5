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
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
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

CREATE TABLE IF NOT EXISTS attendance (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    attendance_date DATE NOT NULL,
    status ENUM('Present','Late','Absent','Excused') NOT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_attendance (student_id, attendance_date),
    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS grades (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    student_id INT UNSIGNED NOT NULL,
    subject VARCHAR(100) NOT NULL,
    period ENUM('Prelim','Midterm','Final') NOT NULL,
    grade DECIMAL(5,2) NOT NULL CHECK (grade BETWEEN 0 AND 100),
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY uq_grade (student_id, subject, period),
    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE RESTRICT
) ENGINE=InnoDB;

-- Change history for attendance, grades and account actions.
CREATE TABLE IF NOT EXISTS record_audit (
    id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_id INT UNSIGNED NOT NULL,
    student_id INT UNSIGNED NULL,
    student_label VARCHAR(160) NULL,
    record_type ENUM('attendance','grade','profile','password') NOT NULL,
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
INSERT IGNORE INTO students (id,user_id,teacher_id,student_number,section) VALUES (1,2,1,'2026-001','BSIT 3-1');
INSERT IGNORE INTO attendance (student_id,attendance_date,status) VALUES
(1,CURDATE()-INTERVAL 4 DAY,'Present'),(1,CURDATE()-INTERVAL 3 DAY,'Late'),
(1,CURDATE()-INTERVAL 2 DAY,'Absent'),(1,CURDATE()-INTERVAL 1 DAY,'Excused');
-- ITEC 116 has all three periods, so it shows a final weighted grade and remark.
INSERT IGNORE INTO grades (student_id,subject,period,grade) VALUES
(1,'ITEC 116','Prelim',92.50),(1,'ITEC 116','Midterm',94.00),(1,'ITEC 116','Final',95.00),
(1,'Web Development','Prelim',90.00);
