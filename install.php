<?php
declare(strict_types=1);

// First-run installer. Creates the database, tables and demo rows when they are
// missing, so a fresh copy runs without importing setup.sql by hand. setup.sql
// stays the single source of truth and is still importable in phpMyAdmin.

// Raised whenever setup.sql gains something an existing database also needs.
const SCHEMA_VERSION = 4;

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
