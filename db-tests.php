<?php
declare(strict_types=1);
// Database tests. Run with: php db-tests.php
//
// Creates a throwaway database, lets install.php build the schema, exercises the
// monitoring queries against it and drops it again. MySQL must be running and
// the configured user needs CREATE and DROP. Nothing touches the real database:
// the name must end in _test or the script refuses to run.

if (PHP_SAPI !== 'cli') { http_response_code(403); exit("CLI only.\n"); }

$database = $argv[1] ?? 'student_monitor_test';
if (!str_ends_with($database, '_test')) exit("Refusing to use \"$database\": the test database name must end in _test.\n");

// bootstrap.php reads the name through config.php, so point it at the test copy.
putenv("MONITOR_DB_NAME=$database");
$_SERVER['SCRIPT_NAME'] = '/db-tests.php';
require __DIR__.'/bootstrap.php';

$config = require __DIR__.'/config.php';
$server = new PDO("mysql:host={$config['host']};port={$config['port']}", $config['user'], $config['pass'], DB_OPTIONS);
$server->exec("DROP DATABASE IF EXISTS `$database`");

$checks = [];
$check = function(string $name, callable $test) use (&$checks): void {
    try { $checks[$name] = $test() === true; }
    catch (Throwable $error) { $checks[$name] = false; echo '  ('.get_class($error).': '.$error->getMessage().")\n"; }
};

// --- installation ---------------------------------------------------------
$check('Auto-install creates the database and schema', function() {
    $tables = db()->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
    sort($tables);
    return $tables === ['attendance','grades','login_limits','record_audit','schema_meta','students','teacher_invites','users'];
});
$check('Installer records the schema version', fn()=>
    (int)db()->query("SELECT meta_value FROM schema_meta WHERE meta_key='version'")->fetchColumn() === SCHEMA_VERSION);
$check('Default accounts and records are seeded', fn()=>
    (int)one('SELECT COUNT(*) n FROM users')['n'] === 3
    && (int)one('SELECT COUNT(*) n FROM students')['n'] === 1
    && (int)one('SELECT COUNT(*) n FROM attendance')['n'] === 4
    && (int)one('SELECT COUNT(*) n FROM grades')['n'] === 4);
$check('Running the installer again changes nothing', function() {
    ensureSchema(db());
    return (int)one('SELECT COUNT(*) n FROM users')['n'] === 3;
});
$check('Roles are admin, teacher and student', fn()=>
    one("SHOW COLUMNS FROM users LIKE 'role'")['Type'] === "enum('admin','teacher','student')");
$check('A default administrator exists and must change its password', function() {
    $admin = one("SELECT role,must_change FROM users WHERE username='admin'");
    return $admin !== null && $admin['role'] === 'admin' && (int)$admin['must_change'] === 1
        && password_verify('AdminDemo!2026', one("SELECT password_hash FROM users WHERE username='admin'")['password_hash']);
});
$check('Attendance accepts all four statuses', function() {
    $type = one("SHOW COLUMNS FROM attendance LIKE 'status'")['Type'];
    return $type === "enum('Present','Late','Absent','Excused')";
});

// --- attendance ----------------------------------------------------------
$teacherId = (int)one("SELECT id FROM users WHERE username='teacher'")['id'];
$studentId = (int)one('SELECT id FROM students LIMIT 1')['id'];

$check('Saving the same date updates instead of duplicating', function() use ($studentId) {
    $date = date('Y-m-d', strtotime('-10 day'));
    $before = (int)one('SELECT COUNT(*) n FROM attendance WHERE student_id=?',[$studentId])['n'];
    query('INSERT INTO attendance (student_id,attendance_date,status) VALUES (?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status)',[$studentId,$date,'Absent']);
    query('INSERT INTO attendance (student_id,attendance_date,status) VALUES (?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status)',[$studentId,$date,'Present']);
    $after = (int)one('SELECT COUNT(*) n FROM attendance WHERE student_id=?',[$studentId])['n'];
    $status = one('SELECT status FROM attendance WHERE student_id=? AND attendance_date=?',[$studentId,$date])['status'];
    query('DELETE FROM attendance WHERE student_id=? AND attendance_date=?',[$studentId,$date]);
    return $after === $before + 1 && $status === 'Present';
});
$check('Rate counts late as present and excludes excused', function() use ($studentId) {
    // Seeded: one present, one late, one absent, one excused.
    $stats = summary($studentId);
    return (int)$stats['total'] === 4 && (int)$stats['present'] === 2 && (int)$stats['late'] === 1
        && (int)$stats['excused'] === 1 && $stats['counted'] === 3 && $stats['rate'] === 66.7;
});
$check('Date range filter narrows the history', function() use ($studentId) {
    $all = attendanceRows($studentId);
    $window = attendanceRows($studentId, date('Y-m-d', strtotime('-2 day')), date('Y-m-d', strtotime('-1 day')));
    return count($all) === 4 && count($window) === 2;
});

// --- grades --------------------------------------------------------------
$check('Weighted grade and remark come from the stored rows', function() use ($studentId) {
    $subjects = summary($studentId)['subjects'];
    // ITEC 116: 92.50 / 94.00 / 95.00 at 30 / 30 / 40 = 93.95, complete.
    return $subjects['ITEC 116']['weighted'] === 93.95
        && $subjects['ITEC 116']['remark'] === 'Passed'
        && $subjects['Web Development']['remark'] === 'Provisional';
});
$check('Re-saving a subject and period corrects the grade', function() use ($studentId) {
    query('INSERT INTO grades (student_id,subject,period,grade) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE grade=VALUES(grade)',[$studentId,'ITEC 116','Final',88.00]);
    $corrected = (float)one("SELECT grade FROM grades WHERE student_id=? AND subject='ITEC 116' AND period='Final'",[$studentId])['grade'];
    query('UPDATE grades SET grade=95.00 WHERE student_id=? AND subject=? AND period=?',[$studentId,'ITEC 116','Final']);
    return $corrected === 88.0 && (int)one('SELECT COUNT(*) n FROM grades WHERE student_id=?',[$studentId])['n'] === 4;
});
$check('Grades outside 0-100 are rejected by the database', function() use ($studentId) {
    try {
        query('INSERT INTO grades (student_id,subject,period,grade) VALUES (?,?,?,?)',[$studentId,'Out of range','Prelim',120.00]);
        return false;
    } catch (PDOException) { return true; }
});

// --- ownership, uniqueness, class monitoring ------------------------------
$check('Duplicate student numbers are rejected', function() use ($studentId) {
    try {
        query("INSERT INTO users (username,password_hash,role,display_name) VALUES ('2026-001','x','student','Copy')");
        return false;
    } catch (PDOException $error) { return (int)($error->errorInfo[1] ?? 0) === 1062; }
});
$check('Class progress flags low attendance', function() use ($teacherId, $studentId) {
    $progress = classProgress($teacherId);
    $row = $progress[0];
    return count($progress) === 1 && (int)$row['id'] === $studentId
        && $row['rate'] === 66.7 && $row['low_attendance'] === true
        && count(atRisk($progress)) === 1;
});
$check('Class totals summarise the section', function() use ($teacherId) {
    $totals = classTotals(classProgress($teacherId));
    return $totals['students'] === 1 && $totals['at_risk'] === 1 && $totals['rate'] === 66.7;
});

// --- audit trail ----------------------------------------------------------
$check('Audit records a change and ignores a no-op', function() use ($teacherId, $studentId) {
    audit($teacherId, $studentId, 'attendance', '2026-01-05', 'Absent', 'Present');
    audit($teacherId, $studentId, 'attendance', '2026-01-06', 'Present', 'Present');
    $trail = auditTrail($studentId);
    return count($trail) === 1 && $trail[0]['old_value'] === 'Absent'
        && $trail[0]['new_value'] === 'Present' && $trail[0]['actor'] === 'Demo Teacher';
});
$check('Audit rows require a real actor and student', function() {
    try { audit(9999, 9999, 'grade', 'nobody', null, '100'); return false; }
    catch (PDOException $error) { return (int)($error->errorInfo[1] ?? 0) === 1452; }
});

// --- login throttle -------------------------------------------------------
$check('Throttle cleanup removes only expired windows', function() {
    query("INSERT INTO login_limits (limit_key,attempts,window_start) VALUES ('old',5,NOW()-INTERVAL 2 DAY),('fresh',2,NOW())");
    query('DELETE FROM login_limits WHERE window_start < NOW()-INTERVAL 1 DAY');
    $keys = array_column(all('SELECT limit_key FROM login_limits'), 'limit_key');
    return $keys === ['fresh'];
});

// --- teacher invites ------------------------------------------------------
$issue = function(int $teacherId, string $expires = '+7 day') {
    $code = bin2hex(random_bytes(16));
    query('INSERT INTO teacher_invites (code_hash,created_by,expires_at) VALUES (?,?,?)',
        [inviteHash($code), $teacherId, date('Y-m-d H:i:s', strtotime($expires))]);
    return $code;
};
// Mirrors the register action: claim an open invite, create the teacher, mark it used.
$redeem = function(string $code, string $username) {
    db()->beginTransaction();
    $invite = one('SELECT id FROM teacher_invites WHERE code_hash=? AND used_by IS NULL AND expires_at > NOW() FOR UPDATE',[inviteHash($code)]);
    if (!$invite) { db()->rollBack(); return false; }
    query("INSERT INTO users (username,password_hash,role,display_name,must_change) VALUES (?,?,'teacher',?,0)",
        [$username, password_hash('InviteTest!2026', PASSWORD_DEFAULT), 'Invited Teacher']);
    $newId = (int)db()->lastInsertId();
    query('UPDATE teacher_invites SET used_by=?,used_at=NOW() WHERE id=? AND used_by IS NULL',[$newId,$invite['id']]);
    db()->commit();
    return $newId;
};

$check('Only the hash of an invite code is stored', function() use ($issue, $teacherId) {
    $code = $issue($teacherId);
    $stored = one('SELECT code_hash FROM teacher_invites WHERE code_hash=?',[inviteHash($code)]);
    $plain = one('SELECT id FROM teacher_invites WHERE code_hash=?',[$code]);
    return $stored !== null && $plain === null && strlen($stored['code_hash']) === 64;
});
$check('A valid code creates a teacher and is then spent', function() use ($issue, $redeem, $teacherId) {
    $code = $issue($teacherId);
    $newId = $redeem($code, 'invited_one');
    $account = one('SELECT role,must_change FROM users WHERE id=?',[$newId]);
    $invite = one('SELECT used_by,used_at FROM teacher_invites WHERE code_hash=?',[inviteHash($code)]);
    return $account['role'] === 'teacher' && (int)$account['must_change'] === 0
        && (int)$invite['used_by'] === $newId && $invite['used_at'] !== null;
});
$check('The same code cannot be redeemed twice', function() use ($issue, $redeem, $teacherId) {
    $code = $issue($teacherId);
    $redeem($code, 'invited_two');
    return $redeem($code, 'invited_three') === false
        && one("SELECT id FROM users WHERE username='invited_three'") === null;
});
$check('An expired code is refused', function() use ($issue, $redeem, $teacherId) {
    $code = $issue($teacherId, '-1 day');
    return $redeem($code, 'invited_expired') === false;
});
$check('An unknown code is refused', fn()=>
    $redeem(bin2hex(random_bytes(16)), 'invited_unknown') === false);
$check('A revoked code stops working', function() use ($issue, $redeem, $teacherId) {
    $code = $issue($teacherId);
    query('DELETE FROM teacher_invites WHERE code_hash=? AND used_by IS NULL',[inviteHash($code)]);
    return $redeem($code, 'invited_revoked') === false;
});
$check('Open invite count ignores used and expired codes', function() use ($issue, $redeem, $teacherId) {
    query('DELETE FROM teacher_invites WHERE created_by=?',[$teacherId]);
    $issue($teacherId);
    $issue($teacherId, '-1 day');
    $redeem($issue($teacherId), 'invited_counted');
    return openInviteCount($teacherId) === 1 && count(invitesFor($teacherId)) === 3;
});
$check('Invites are listed only for the account that issued them', function() use ($issue, $teacherId) {
    $other = (int)one("SELECT id FROM users WHERE username='admin'")['id'];
    $issue($other);
    return count(invitesFor($other)) === 1 && count(invitesFor($teacherId)) !== 1;
});
$check('Registration attempts are throttled by key', function() {
    query("DELETE FROM login_limits WHERE limit_key='throttle-probe'");
    $first = reserveAttempt('throttle-probe');
    $second = reserveAttempt('throttle-probe');
    return $first === 1 && $second === 2;
});

// --- deleting student information -----------------------------------------
$check('Deleting a student removes the profile, login, attendance and grades', function() use ($teacherId) {
    db()->beginTransaction();
    query("INSERT INTO users (username,password_hash,role,display_name,must_change) VALUES ('2026-099','x','student','Doomed Student',1)");
    $userId = (int)db()->lastInsertId();
    query('INSERT INTO students (user_id,teacher_id,student_number,section) VALUES (?,?,?,?)',[$userId,$teacherId,'2026-099','BSIT 3-1']);
    $studentId = (int)db()->lastInsertId();
    $student = one('SELECT s.*, u.display_name FROM students s JOIN users u ON u.id=s.user_id WHERE s.id=?',[$studentId]);
    query('INSERT INTO attendance (student_id,attendance_date,status) VALUES (?,CURDATE(),?)',[$studentId,'Absent']);
    query('INSERT INTO grades (student_id,subject,period,grade) VALUES (?,?,?,?)',[$studentId,'ITEC 116','Prelim',80.00]);
    audit($teacherId,$studentId,'grade','ITEC 116 - Prelim',null,'80.00',studentLabel($student));
    $removed = deleteStudentRecords($teacherId,$student);
    db()->commit();
    return $removed === ['attendance'=>1,'grades'=>1]
        && one('SELECT id FROM students WHERE id=?',[$studentId]) === null
        && one('SELECT id FROM users WHERE id=?',[$userId]) === null
        && one('SELECT id FROM attendance WHERE student_id=?',[$studentId]) === null
        && one('SELECT id FROM grades WHERE student_id=?',[$studentId]) === null;
});
$check('The change history outlives the deleted student', function() {
    $rows = all("SELECT student_id,student_label,record_type,record_key,old_value,new_value FROM record_audit
        WHERE student_label='Doomed Student (2026-099)' ORDER BY id");
    $deletion = array_values(array_filter($rows, fn($row)=>$row['record_key'] === 'deleted'));
    return count($rows) === 2 && $rows[0]['student_id'] === null && count($deletion) === 1
        && $deletion[0]['new_value'] === null
        && str_contains($deletion[0]['old_value'], '2026-099');
});
$check('Deleting one attendance record leaves the rest', function() use ($studentId) {
    $before = (int)one('SELECT COUNT(*) n FROM attendance WHERE student_id=?',[$studentId])['n'];
    $date = date('Y-m-d', strtotime('-4 day'));
    query('DELETE FROM attendance WHERE student_id=? AND attendance_date=?',[$studentId,$date]);
    $after = (int)one('SELECT COUNT(*) n FROM attendance WHERE student_id=?',[$studentId])['n'];
    query('INSERT INTO attendance (student_id,attendance_date,status) VALUES (?,?,?)',[$studentId,$date,'Present']);
    return $after === $before - 1;
});
$check('Deleting one grade leaves the subject rows intact', function() use ($studentId) {
    query('DELETE FROM grades WHERE student_id=? AND subject=? AND period=?',[$studentId,'ITEC 116','Final']);
    $subjects = summary($studentId)['subjects'];
    $remark = $subjects['ITEC 116']['remark'];
    query('INSERT INTO grades (student_id,subject,period,grade) VALUES (?,?,?,?)',[$studentId,'ITEC 116','Final',95.00]);
    return $remark === 'Provisional' && isset($subjects['Web Development']);
});

// --- upgrade path from the first release ----------------------------------
$check('A version 1 database upgrades in place', function() use ($database) {
    $pdo = db();
    // Recreate what the first release left behind: no audit log, two statuses.
    $pdo->exec('DROP TABLE IF EXISTS teacher_invites');
    $pdo->exec('DROP TABLE IF EXISTS record_audit');
    $pdo->exec("ALTER TABLE attendance MODIFY status ENUM('Present','Absent') NOT NULL");
    $pdo->exec("DELETE FROM users WHERE role='admin'");
    $pdo->exec("ALTER TABLE users MODIFY role ENUM('teacher','student') NOT NULL");
    $pdo->exec('DROP TABLE IF EXISTS schema_meta');
    if (installedVersion($pdo) !== 1) return false;
    ensureSchema($pdo);
    $type = one("SHOW COLUMNS FROM attendance LIKE 'status'")['Type'];
    $auditColumn = one("SHOW COLUMNS FROM record_audit LIKE 'student_id'");
    // The migration writes the administrator's hash itself, so verify it really
    // works rather than only checking that the row exists.
    $migratedAdmin = one("SELECT password_hash FROM users WHERE username='admin' AND role='admin'");
    return installedVersion($pdo) === SCHEMA_VERSION
        && $type === "enum('Present','Late','Absent','Excused')"
        && (bool)$pdo->query("SHOW TABLES LIKE 'record_audit'")->fetch()
        && (bool)$pdo->query("SHOW TABLES LIKE 'teacher_invites'")->fetch()
        && one("SHOW COLUMNS FROM users LIKE 'role'")['Type'] === "enum('admin','teacher','student')"
        && $migratedAdmin !== null
        && password_verify('AdminDemo!2026', $migratedAdmin['password_hash'])
        && $auditColumn['Null'] === 'YES'
        && one("SHOW COLUMNS FROM record_audit LIKE 'student_label'") !== null
        && (int)one('SELECT COUNT(*) n FROM students')['n'] === 1;
});

$server->exec("DROP DATABASE `$database`");

foreach ($checks as $name => $pass) echo ($pass ? 'PASS' : 'FAIL')." - $name\n";
echo count(array_filter($checks)).' of '.count($checks)." database checks passed.\n";
exit(in_array(false, $checks, true) ? 1 : 0);
