<?php
declare(strict_types=1);

// First-run installer. Creates the database, tables and demo rows when they are
// missing, so a fresh copy runs without importing setup.sql by hand. setup.sql
// stays the single source of truth and is still importable in phpMyAdmin.

// Raised whenever setup.sql gains something an existing database also needs.
const SCHEMA_VERSION = 9;

const DB_OPTIONS = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES => false,
];

// The name is interpolated into DDL, so allow identifier characters only.
function databaseName(array $config): string {
    $name = (string)$config['name'];
    if (preg_match('/\A[A-Za-z0-9_]{1,64}\z/', $name) !== 1) {
        throw new RuntimeException('The configured database name is not a valid identifier.');
    }
    return $name;
}

function schemaFile(): string {
    foreach ([__DIR__.'/setup.sql', __DIR__.'/database/setup.sql', __DIR__.'/../database/setup.sql'] as $path) {
        if (is_file($path)) return $path;
    }
    throw new RuntimeException('setup.sql was not found, so the schema cannot be installed automatically.');
}

function schemaStatements(): array {
    $sql = preg_replace('/^\s*--.*$/m', '', (string)file_get_contents(schemaFile()));
    $statements = [];
    foreach (explode(';', (string)$sql) as $statement) {
        $statement = trim($statement);
        // The connection already selects the database, so CREATE DATABASE/USE are skipped.
        if ($statement === '' || preg_match('/\A(?:CREATE\s+DATABASE|USE)\b/i', $statement) === 1) continue;
        $statements[] = $statement;
    }
    return $statements;
}

function connectDatabase(array $config): PDO {
    $name = databaseName($config);
    $dsn = "mysql:host={$config['host']};port={$config['port']};charset=utf8mb4";
    try {
        return new PDO($dsn.";dbname={$name}", $config['user'], $config['pass'], DB_OPTIONS);
    } catch (PDOException $error) {
        // Unknown database (MySQL 1049): connect to the server and create it.
        // A credential or server problem fails again here and is reported as usual.
        $pdo = new PDO($dsn, $config['user'], $config['pass'], DB_OPTIONS);
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `$name`");
        error_log("Student monitor: created missing database `$name`.");
        return $pdo;
    }
}

// Schema probes, so an upgrade step can be written to run twice safely.
function hasTable(PDO $pdo, string $table): bool {
    return (bool)$pdo->query("SELECT 1 FROM information_schema.tables
        WHERE table_schema=DATABASE() AND table_name='$table'")->fetch();
}
function hasColumn(PDO $pdo, string $table, string $column): bool {
    return (bool)$pdo->query("SELECT 1 FROM information_schema.columns
        WHERE table_schema=DATABASE() AND table_name='$table' AND column_name='$column'")->fetch();
}
function hasIndex(PDO $pdo, string $table, string $index): bool {
    return (bool)$pdo->query("SELECT 1 FROM information_schema.statistics
        WHERE table_schema=DATABASE() AND table_name='$table' AND index_name='$index'")->fetch();
}
function hasConstraint(PDO $pdo, string $table, string $name): bool {
    return (bool)$pdo->query("SELECT 1 FROM information_schema.table_constraints
        WHERE table_schema=DATABASE() AND table_name='$table' AND constraint_name='$name'")->fetch();
}
// The active term, created if the table is still empty. Upgrades need one
// before attendance and grades can be given a NOT NULL term.
function activeTermId(PDO $pdo): int {
    $id = $pdo->query('SELECT id FROM terms WHERE is_active=1 ORDER BY id LIMIT 1')->fetchColumn();
    if ($id !== false) return (int)$id;
    $id = $pdo->query('SELECT id FROM terms ORDER BY id LIMIT 1')->fetchColumn();
    if ($id !== false) { $pdo->exec('UPDATE terms SET is_active=1 WHERE id='.(int)$id); return (int)$id; }
    $year = (int)date('n') >= 6 ? (int)date('Y') : (int)date('Y') - 1;
    $pdo->prepare('INSERT INTO terms (school_year,semester,is_active) VALUES (?,?,1)')
        ->execute([$year.'-'.($year + 1), (int)date('n') >= 6 && (int)date('n') <= 10 ? '1st' : '2nd']);
    return (int)$pdo->lastInsertId();
}

// Additive upgrades for databases installed by an earlier version. Every
// statement must be safe to run twice, because a manual import also lands here.
function migrations(): array {
    return [
        2 => [
            "ALTER TABLE attendance MODIFY status ENUM('Present','Late','Absent','Excused') NOT NULL",
            "CREATE TABLE IF NOT EXISTS record_audit (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                actor_id INT UNSIGNED NOT NULL,
                student_id INT UNSIGNED NOT NULL,
                record_type ENUM('attendance','grade','profile','password') NOT NULL,
                record_key VARCHAR(120) NOT NULL,
                old_value VARCHAR(120) NULL,
                new_value VARCHAR(120) NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE RESTRICT,
                FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE RESTRICT,
                INDEX idx_audit_student (student_id, created_at)
            ) ENGINE=InnoDB",
        ],
        3 => [
            "CREATE TABLE IF NOT EXISTS teacher_invites (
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
            ) ENGINE=InnoDB",
        ],
        4 => [
            // The administrator role, and the one account that issues invites.
            "ALTER TABLE users MODIFY role ENUM('admin','teacher','student') NOT NULL",
            // A nowdoc: the bcrypt hash contains $ sequences that a double-quoted
            // PHP string would interpolate away.
            <<<'SQL'
            INSERT IGNORE INTO users (username,password_hash,role,display_name,must_change)
            VALUES ('admin','$2y$12$UeaSS0C01D3NezUCGPJzpeKqlRkHBoQbVKCMxdOtxUldyjMn5uv3K','admin','System Administrator',1)
            SQL,
            // Teachers can now delete students, so the change history must outlive
            // the student row instead of blocking the delete.
            function (PDO $pdo): void {
                $has = fn(string $column): bool => (bool)$pdo->query(
                    "SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE()
                     AND table_name='record_audit' AND column_name='$column'")->fetch();
                if (!$has('student_label')) {
                    $pdo->exec('ALTER TABLE record_audit ADD COLUMN student_label VARCHAR(160) NULL AFTER student_id');
                }
                $pdo->exec('ALTER TABLE record_audit MODIFY student_id INT UNSIGNED NULL');
                // The original foreign key was unnamed, so look it up before replacing it.
                $existing = $pdo->query(
                    "SELECT constraint_name FROM information_schema.key_column_usage
                     WHERE table_schema=DATABASE() AND table_name='record_audit'
                     AND column_name='student_id' AND referenced_table_name='students'")->fetchColumn();
                if ($existing === 'fk_audit_student') return;
                if ($existing !== false) $pdo->exec("ALTER TABLE record_audit DROP FOREIGN KEY `$existing`");
                $pdo->exec('ALTER TABLE record_audit ADD CONSTRAINT fk_audit_student
                    FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE SET NULL');
            },
        ],
        // School year and semester. Existing records join the first term, so a
        // database upgraded from an earlier release reads exactly as before.
        5 => [
            "CREATE TABLE IF NOT EXISTS terms (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                school_year VARCHAR(9) NOT NULL,
                semester ENUM('1st','2nd','Summer') NOT NULL,
                is_active TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_term (school_year, semester),
                INDEX idx_term_active (is_active)
            ) ENGINE=InnoDB",
            function (PDO $pdo): void {
                $term = activeTermId($pdo);
                foreach (['attendance', 'grades'] as $table) {
                    if (!hasColumn($pdo, $table, 'term_id')) {
                        $pdo->exec("ALTER TABLE $table ADD COLUMN term_id INT UNSIGNED NULL AFTER student_id");
                    }
                    $pdo->exec("UPDATE $table SET term_id=$term WHERE term_id IS NULL");
                    $pdo->exec("ALTER TABLE $table MODIFY term_id INT UNSIGNED NOT NULL");
                    if (!hasConstraint($pdo, $table, "fk_{$table}_term")) {
                        $pdo->exec("ALTER TABLE $table ADD CONSTRAINT fk_{$table}_term
                            FOREIGN KEY (term_id) REFERENCES terms(id) ON DELETE RESTRICT");
                    }
                }
                if (!hasIndex($pdo, 'attendance', 'idx_attendance_term')) {
                    $pdo->exec('ALTER TABLE attendance ADD INDEX idx_attendance_term (term_id, attendance_date)');
                }
            },
        ],
        // Subjects become a real list with units, so the overall mark can be a
        // unit-weighted GWA. Existing free-text subjects are converted in place.
        6 => [
            "CREATE TABLE IF NOT EXISTS subjects (
                id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
                code VARCHAR(20) NOT NULL UNIQUE,
                title VARCHAR(100) NOT NULL,
                units DECIMAL(3,1) NOT NULL DEFAULT 3.0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                CONSTRAINT chk_units CHECK (units > 0 AND units <= 12)
            ) ENGINE=InnoDB",
            function (PDO $pdo): void {
                if (!hasColumn($pdo, 'grades', 'subject')) return;   // already converted
                if (!hasColumn($pdo, 'grades', 'subject_id')) {
                    $pdo->exec('ALTER TABLE grades ADD COLUMN subject_id INT UNSIGNED NULL AFTER student_id');
                }
                // One subject row per distinct name, with a code that stays unique
                // even when two long names share their first twenty characters.
                $names = $pdo->query('SELECT DISTINCT subject FROM grades WHERE subject_id IS NULL')
                    ->fetchAll(PDO::FETCH_COLUMN);
                $find = $pdo->prepare('SELECT id FROM subjects WHERE code=? OR title=? LIMIT 1');
                $taken = $pdo->prepare('SELECT 1 FROM subjects WHERE code=?');
                $insert = $pdo->prepare('INSERT INTO subjects (code,title,units) VALUES (?,?,3.0)');
                $assign = $pdo->prepare('UPDATE grades SET subject_id=? WHERE subject=? AND subject_id IS NULL');
                foreach ($names as $name) {
                    $find->execute([mb_substr((string)$name, 0, 20), $name]);
                    $id = $find->fetchColumn();
                    if ($id === false) {
                        $base = mb_substr((string)$name, 0, 20);
                        $code = $base;
                        for ($n = 2; ; $n++) {
                            $taken->execute([$code]);
                            if (!$taken->fetch()) break;
                            $code = mb_substr($base, 0, 20 - strlen((string)$n) - 1).'-'.$n;
                        }
                        $insert->execute([$code, mb_substr((string)$name, 0, 100)]);
                        $id = (int)$pdo->lastInsertId();
                    }
                    $assign->execute([$id, $name]);
                }
                $pdo->exec('ALTER TABLE grades MODIFY subject_id INT UNSIGNED NOT NULL');
                // uq_grade leads with student_id, so it is also the index the
                // student_id foreign key relies on. A scaffold index holds that
                // place while the unique key is replaced, or InnoDB refuses the
                // drop with error 1553.
                if (hasIndex($pdo, 'grades', 'uq_grade')) {
                    if (!hasIndex($pdo, 'grades', 'tmp_grade_student')) {
                        $pdo->exec('ALTER TABLE grades ADD INDEX tmp_grade_student (student_id)');
                    }
                    $pdo->exec('ALTER TABLE grades DROP INDEX uq_grade');
                }
                $pdo->exec('ALTER TABLE grades ADD UNIQUE KEY uq_grade (student_id, subject_id, period, term_id)');
                if (hasIndex($pdo, 'grades', 'tmp_grade_student')) {
                    $pdo->exec('ALTER TABLE grades DROP INDEX tmp_grade_student');
                }
                if (!hasConstraint($pdo, 'grades', 'fk_grades_subject')) {
                    $pdo->exec('ALTER TABLE grades ADD CONSTRAINT fk_grades_subject
                        FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE RESTRICT');
                }
                $pdo->exec('ALTER TABLE grades DROP COLUMN subject');
            },
        ],
        // Attendance gains an optional subject. Existing rows keep subject_id
        // NULL, which still means the whole day.
        7 => [
            function (PDO $pdo): void {
                if (!hasColumn($pdo, 'attendance', 'subject_id')) {
                    $pdo->exec('ALTER TABLE attendance ADD COLUMN subject_id INT UNSIGNED NULL AFTER attendance_date');
                }
                // A unique index ignores NULLs, so the key uses a stored column
                // that turns "whole day" into 0.
                if (!hasColumn($pdo, 'attendance', 'subject_key')) {
                    $pdo->exec('ALTER TABLE attendance ADD COLUMN subject_key INT UNSIGNED
                        AS (COALESCE(subject_id,0)) STORED AFTER subject_id');
                }
                // Same as for grades: keep an index on student_id in place while
                // the unique key is swapped, so the foreign key never loses one.
                if (hasIndex($pdo, 'attendance', 'uq_attendance')) {
                    if (!hasIndex($pdo, 'attendance', 'tmp_att_student')) {
                        $pdo->exec('ALTER TABLE attendance ADD INDEX tmp_att_student (student_id)');
                    }
                    $pdo->exec('ALTER TABLE attendance DROP INDEX uq_attendance');
                }
                $pdo->exec('ALTER TABLE attendance ADD UNIQUE KEY uq_attendance
                    (student_id, attendance_date, subject_key)');
                if (hasIndex($pdo, 'attendance', 'tmp_att_student')) {
                    $pdo->exec('ALTER TABLE attendance DROP INDEX tmp_att_student');
                }
                if (!hasConstraint($pdo, 'attendance', 'fk_attendance_subject')) {
                    $pdo->exec('ALTER TABLE attendance ADD CONSTRAINT fk_attendance_subject
                        FOREIGN KEY (subject_id) REFERENCES subjects(id) ON DELETE RESTRICT');
                }
            },
        ],
        // Co-teachers. The existing single teacher becomes the adviser.
        8 => [
            "CREATE TABLE IF NOT EXISTS student_teachers (
                student_id INT UNSIGNED NOT NULL,
                teacher_id INT UNSIGNED NOT NULL,
                is_adviser TINYINT(1) NOT NULL DEFAULT 0,
                added_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (student_id, teacher_id),
                FOREIGN KEY (student_id) REFERENCES students(id) ON DELETE CASCADE,
                FOREIGN KEY (teacher_id) REFERENCES users(id) ON DELETE RESTRICT,
                INDEX idx_st_teacher (teacher_id)
            ) ENGINE=InnoDB",
            'INSERT IGNORE INTO student_teachers (student_id,teacher_id,is_adviser)
                SELECT id, teacher_id, 1 FROM students',
        ],
        // Offline password recovery and the optional second factor.
        9 => [
            "CREATE TABLE IF NOT EXISTS password_resets (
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
            ) ENGINE=InnoDB",
            function (PDO $pdo): void {
                if (!hasColumn($pdo, 'users', 'totp_secret')) {
                    $pdo->exec('ALTER TABLE users ADD COLUMN totp_secret VARCHAR(64) NULL AFTER auth_version');
                }
                if (!hasColumn($pdo, 'users', 'totp_enabled')) {
                    $pdo->exec('ALTER TABLE users ADD COLUMN totp_enabled TINYINT(1) NOT NULL DEFAULT 0 AFTER totp_secret');
                }
                $pdo->exec("ALTER TABLE record_audit MODIFY record_type
                    ENUM('attendance','grade','profile','password','import','teacher') NOT NULL");
            },
        ],
    ];
}

function installedVersion(PDO $pdo): int {
    try {
        $version = $pdo->query("SELECT meta_value FROM schema_meta WHERE meta_key='version'")->fetchColumn();
        if ($version !== false) return (int)$version;
    } catch (PDOException) {
        // schema_meta is missing: either an empty database or a version 1 install.
    }
    // Tables but no recorded version means the first release's schema.
    return $pdo->query("SHOW TABLES LIKE 'users'")->fetch() ? 1 : 0;
}

function ensureSchema(PDO $pdo): void {
    if (installedVersion($pdo) === SCHEMA_VERSION) return;
    // Serialize concurrent requests so two of them cannot install or upgrade at once.
    $locked = (int)$pdo->query("SELECT GET_LOCK('student_monitor_install', 10)")->fetchColumn() === 1;
    try {
        $version = installedVersion($pdo);
        if ($version === SCHEMA_VERSION) return;
        if ($version === 0) {
            foreach (schemaStatements() as $statement) $pdo->exec($statement);
            error_log('Student monitor: installed the database schema and demo data.');
        } else {
            foreach (migrations() as $target => $steps) {
                if ($target <= $version) continue;
                $pdo->exec('CREATE TABLE IF NOT EXISTS schema_meta (meta_key VARCHAR(32) PRIMARY KEY, meta_value VARCHAR(64) NOT NULL) ENGINE=InnoDB');
                // A step is either SQL to run as-is or a closure that inspects
                // the schema first, for changes MySQL cannot express idempotently.
                foreach ($steps as $step) { is_callable($step) ? $step($pdo) : $pdo->exec($step); }
                error_log("Student monitor: upgraded the database to schema version $target.");
            }
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS schema_meta (meta_key VARCHAR(32) PRIMARY KEY, meta_value VARCHAR(64) NOT NULL) ENGINE=InnoDB');
        $pdo->prepare("INSERT INTO schema_meta (meta_key,meta_value) VALUES ('version',?) ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value)")
            ->execute([(string)SCHEMA_VERSION]);
    } finally {
        if ($locked) $pdo->query("SELECT RELEASE_LOCK('student_monitor_install')");
    }
}
