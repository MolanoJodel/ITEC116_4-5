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
    return $tables === ['attendance','grades','login_limits','password_resets','record_audit','schema_meta','student_teachers','students','subjects','teacher_invites','terms','users'];
});
$check('Installer records the schema version', fn()=>
    (int)db()->query("SELECT meta_value FROM schema_meta WHERE meta_key='version'")->fetchColumn() === SCHEMA_VERSION);
$check('Default accounts and records are seeded', fn()=>
    (int)one('SELECT COUNT(*) n FROM users')['n'] === 3
    && (int)one('SELECT COUNT(*) n FROM students')['n'] === 1
    && (int)one('SELECT COUNT(*) n FROM attendance')['n'] === 4
    && (int)one('SELECT COUNT(*) n FROM grades')['n'] === 4
    && (int)one('SELECT COUNT(*) n FROM terms')['n'] === 1
    && (int)one('SELECT COUNT(*) n FROM subjects')['n'] === 2
    && (int)one('SELECT COUNT(*) n FROM student_teachers')['n'] === 1);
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
$termId = (int)one('SELECT id FROM terms WHERE is_active=1')['id'];
$itec = (int)one("SELECT id FROM subjects WHERE code='ITEC 116'")['id'];
$webdev = (int)one("SELECT id FROM subjects WHERE code='ITEC 110'")['id'];
// InnoDB names a foreign key itself unless the DDL names it, so the downgrade
// test looks the name up rather than guessing it.
$fkName = function(string $table, string $column): ?string {
    $row = one("SELECT constraint_name FROM information_schema.key_column_usage
        WHERE table_schema=DATABASE() AND table_name=? AND column_name=?
        AND referenced_table_name IS NOT NULL LIMIT 1",[$table,$column]);
    return $row['constraint_name'] ?? null;
};
$dropFk = function(string $table, string $column) use ($fkName): void {
    $name = $fkName($table,$column);
    if ($name !== null) db()->exec("ALTER TABLE `$table` DROP FOREIGN KEY `$name`");
};

$check('Saving the same date updates instead of duplicating', function() use ($studentId) {
    $date = date('Y-m-d', strtotime('-10 day'));
    $before = (int)one('SELECT COUNT(*) n FROM attendance WHERE student_id=?',[$studentId])['n'];
    query('INSERT INTO attendance (student_id,term_id,attendance_date,status) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status)',[$studentId,$GLOBALS['termId'],$date,'Absent']);
    query('INSERT INTO attendance (student_id,term_id,attendance_date,status) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status)',[$studentId,$GLOBALS['termId'],$date,'Present']);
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
        && $subjects['ITEC 110']['remark'] === 'Provisional';
});
$check('Re-saving a subject and period corrects the grade', function() use ($studentId,$itec,$termId) {
    query('INSERT INTO grades (student_id,subject_id,term_id,period,grade) VALUES (?,?,?,?,?) ON DUPLICATE KEY UPDATE grade=VALUES(grade)',[$studentId,$itec,$termId,'Final',88.00]);
    $corrected = (float)one('SELECT grade FROM grades WHERE student_id=? AND subject_id=? AND term_id=? AND period=?',[$studentId,$itec,$termId,'Final'])['grade'];
    query('UPDATE grades SET grade=95.00 WHERE student_id=? AND subject_id=? AND term_id=? AND period=?',[$studentId,$itec,$termId,'Final']);
    return $corrected === 88.0 && (int)one('SELECT COUNT(*) n FROM grades WHERE student_id=?',[$studentId])['n'] === 4;
});
$check('Grades outside 0-100 are rejected by the database', function() use ($studentId,$itec,$termId) {
    try {
        query('INSERT INTO grades (student_id,subject_id,term_id,period,grade) VALUES (?,?,?,?,?)',[$studentId,$itec,$termId,'Prelim',120.00]);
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
$check('Class progress follows the teaching team', function() use ($teacherId, $studentId) {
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
    query('INSERT INTO student_teachers (student_id,teacher_id,is_adviser) VALUES (?,?,1)',[$studentId,$teacherId]);
    $student = one('SELECT s.*, u.display_name FROM students s JOIN users u ON u.id=s.user_id WHERE s.id=?',[$studentId]);
    query('INSERT INTO attendance (student_id,term_id,attendance_date,status) VALUES (?,?,CURDATE(),?)',[$studentId,$GLOBALS['termId'],'Absent']);
    query('INSERT INTO grades (student_id,subject_id,term_id,period,grade) VALUES (?,?,?,?,?)',[$studentId,$GLOBALS['itec'],$GLOBALS['termId'],'Prelim',80.00]);
    audit($teacherId,$studentId,'grade','ITEC 116 - Prelim',null,'80.00',studentLabel($student));
    $removed = deleteStudentRecords($teacherId,$student);
    db()->commit();
    return $removed === ['attendance'=>1,'grades'=>1]
        && one('SELECT id FROM students WHERE id=?',[$studentId]) === null
        && one('SELECT id FROM users WHERE id=?',[$userId]) === null
        && one('SELECT id FROM attendance WHERE student_id=?',[$studentId]) === null
        && one('SELECT id FROM grades WHERE student_id=?',[$studentId]) === null
        && one('SELECT teacher_id FROM student_teachers WHERE student_id=?',[$studentId]) === null;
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
    query('INSERT INTO attendance (student_id,term_id,attendance_date,status) VALUES (?,?,?,?)',[$studentId,$GLOBALS['termId'],$date,'Present']);
    return $after === $before - 1;
});
$check('Deleting one grade leaves the subject rows intact', function() use ($studentId,$itec,$termId) {
    query('DELETE FROM grades WHERE student_id=? AND subject_id=? AND term_id=? AND period=?',[$studentId,$itec,$termId,'Final']);
    $subjects = summary($studentId)['subjects'];
    $remark = $subjects['ITEC 116']['remark'];
    query('INSERT INTO grades (student_id,subject_id,term_id,period,grade) VALUES (?,?,?,?,?)',[$studentId,$itec,$termId,'Final',95.00]);
    return $remark === 'Provisional' && isset($subjects['ITEC 110']);
});


// --- school year and semester ---------------------------------------------
$check('The installer seeds one active term and records carry it', function() use ($termId) {
    $term = one('SELECT school_year,semester,is_active FROM terms WHERE id=?',[$termId]);
    $orphans = (int)one('SELECT COUNT(*) n FROM attendance WHERE term_id<>?',[$termId])['n']
        + (int)one('SELECT COUNT(*) n FROM grades WHERE term_id<>?',[$termId])['n'];
    return $term !== null && (int)$term['is_active'] === 1 && $orphans === 0;
});
$check('Only one term is active at a time', function() use ($termId) {
    query("INSERT INTO terms (school_year,semester,is_active) VALUES ('2027-2028','2nd',0)");
    $second = (int)db()->lastInsertId();
    query('UPDATE terms SET is_active=0 WHERE is_active=1');
    query('UPDATE terms SET is_active=1 WHERE id=?',[$second]);
    $active = all('SELECT id FROM terms WHERE is_active=1');
    query('UPDATE terms SET is_active=0 WHERE id=?',[$second]);
    query('UPDATE terms SET is_active=1 WHERE id=?',[$termId]);
    return count($active) === 1 && (int)$active[0]['id'] === $second;
});
$check('The same school year and semester cannot be added twice', function() {
    try { query("INSERT INTO terms (school_year,semester) VALUES ('2026-2027','1st')"); return false; }
    catch (PDOException $error) { return (int)($error->errorInfo[1] ?? 0) === 1062; }
});
$check('A term filter narrows attendance and grades', function() use ($studentId,$termId,$itec) {
    query("INSERT INTO terms (school_year,semester,is_active) VALUES ('2028-2029','1st',0)");
    $other = (int)db()->lastInsertId();
    query('INSERT INTO grades (student_id,subject_id,term_id,period,grade) VALUES (?,?,?,?,?)',[$studentId,$itec,$other,'Prelim',70.00]);
    $thisTerm = count(gradeRows($studentId,$termId));
    $everyTerm = count(gradeRows($studentId,0));
    $otherTerm = count(gradeRows($studentId,$other));
    query('DELETE FROM grades WHERE term_id=?',[$other]);
    query('DELETE FROM terms WHERE id=?',[$other]);
    return $thisTerm === 4 && $everyTerm === 5 && $otherTerm === 1;
});
$check('The same subject and period may be graded again in another term', function() use ($studentId,$termId,$itec) {
    query("INSERT INTO terms (school_year,semester,is_active) VALUES ('2029-2030','1st',0)");
    $other = (int)db()->lastInsertId();
    query('INSERT INTO grades (student_id,subject_id,term_id,period,grade) VALUES (?,?,?,?,?)',[$studentId,$itec,$other,'Prelim',61.00]);
    $rows = (int)one('SELECT COUNT(*) n FROM grades WHERE student_id=? AND subject_id=? AND period=?',[$studentId,$itec,'Prelim'])['n'];
    $duplicate = false;
    try { query('INSERT INTO grades (student_id,subject_id,term_id,period,grade) VALUES (?,?,?,?,?)',[$studentId,$itec,$other,'Prelim',62.00]); }
    catch (PDOException $error) { $duplicate = (int)($error->errorInfo[1] ?? 0) === 1062; }
    query('DELETE FROM grades WHERE term_id=?',[$other]);
    query('DELETE FROM terms WHERE id=?',[$other]);
    return $rows === 2 && $duplicate;
});

// --- subjects and the unit-weighted GWA -----------------------------------
$check('Subjects carry units and a unique code', function() use ($itec) {
    $subject = one('SELECT code,title,units FROM subjects WHERE id=?',[$itec]);
    $duplicate = false;
    try { query("INSERT INTO subjects (code,title,units) VALUES ('ITEC 116','Copy',3.0)"); }
    catch (PDOException $error) { $duplicate = (int)($error->errorInfo[1] ?? 0) === 1062; }
    return $subject['code'] === 'ITEC 116' && (float)$subject['units'] === 3.0 && $duplicate;
});
$check('The database refuses units outside its range', function() {
    try { query("INSERT INTO subjects (code,title,units) VALUES ('BAD 1','Bad units',0)"); return false; }
    catch (PDOException) { return true; }
});
$check('The GWA weights subject marks by their units', function() use ($studentId,$termId,$itec,$webdev) {
    // ITEC 116 is complete at 93.95; give it 5 units against 1 for the other,
    // then check the overall figure moves towards it.
    query('UPDATE subjects SET units=5.0 WHERE id=?',[$itec]);
    query('UPDATE subjects SET units=1.0 WHERE id=?',[$webdev]);
    $stats = summary($studentId,$termId);
    $expected = round((93.95*5.0 + 90.0*1.0)/6.0, 2);
    $units = totalUnits($stats['subjects']);
    query('UPDATE subjects SET units=3.0 WHERE id IN (?,?)',[$itec,$webdev]);
    return $stats['weighted'] === $expected && $units === 6.0;
});
$check('A subject in use cannot be deleted', function() use ($itec) {
    try { query('DELETE FROM subjects WHERE id=?',[$itec]); return false; }
    catch (PDOException $error) { return (int)($error->errorInfo[1] ?? 0) === 1451; }
});

// --- attendance per subject -------------------------------------------------
$check('A whole day and a subject can be recorded on one date', function() use ($studentId,$termId,$itec) {
    $date = date('Y-m-d', strtotime('-9 day'));
    query('INSERT INTO attendance (student_id,term_id,attendance_date,subject_id,status) VALUES (?,?,?,NULL,?)',[$studentId,$termId,$date,'Present']);
    query('INSERT INTO attendance (student_id,term_id,attendance_date,subject_id,status) VALUES (?,?,?,?,?)',[$studentId,$termId,$date,$itec,'Absent']);
    $rows = all('SELECT subject_id,status FROM attendance WHERE student_id=? AND attendance_date=? ORDER BY COALESCE(subject_id,0)',[$studentId,$date]);
    query('DELETE FROM attendance WHERE student_id=? AND attendance_date=?',[$studentId,$date]);
    return count($rows) === 2 && $rows[0]['subject_id'] === null && $rows[0]['status'] === 'Present'
        && (int)$rows[1]['subject_id'] === $itec && $rows[1]['status'] === 'Absent';
});
$check('One date and subject holds one record, whole-day records included', function() use ($studentId,$termId,$itec) {
    // A plain unique index ignores NULL, so the generated subject_key column is
    // what stops a second whole-day row for the same date.
    $date = date('Y-m-d', strtotime('-8 day'));
    query('INSERT INTO attendance (student_id,term_id,attendance_date,subject_id,status) VALUES (?,?,?,NULL,?)',[$studentId,$termId,$date,'Present']);
    $wholeDay = false; $perSubject = false;
    try { query('INSERT INTO attendance (student_id,term_id,attendance_date,subject_id,status) VALUES (?,?,?,NULL,?)',[$studentId,$termId,$date,'Absent']); }
    catch (PDOException $error) { $wholeDay = (int)($error->errorInfo[1] ?? 0) === 1062; }
    query('INSERT INTO attendance (student_id,term_id,attendance_date,subject_id,status) VALUES (?,?,?,?,?)',[$studentId,$termId,$date,$itec,'Late']);
    try { query('INSERT INTO attendance (student_id,term_id,attendance_date,subject_id,status) VALUES (?,?,?,?,?)',[$studentId,$termId,$date,$itec,'Absent']); }
    catch (PDOException $error) { $perSubject = (int)($error->errorInfo[1] ?? 0) === 1062; }
    $count = (int)one('SELECT COUNT(*) n FROM attendance WHERE student_id=? AND attendance_date=?',[$studentId,$date])['n'];
    query('DELETE FROM attendance WHERE student_id=? AND attendance_date=?',[$studentId,$date]);
    return $wholeDay && $perSubject && $count === 2;
});
$check('Per-subject records count towards the rate and name their subject', function() use ($studentId,$termId,$itec) {
    $date = date('Y-m-d', strtotime('-7 day'));
    query('INSERT INTO attendance (student_id,term_id,attendance_date,subject_id,status) VALUES (?,?,?,?,?)',[$studentId,$termId,$date,$itec,'Absent']);
    $stats = summary($studentId,$termId);
    $row = array_values(array_filter(attendanceRows($studentId,'','',$termId), fn($r)=>$r['attendance_date'] === $date))[0];
    query('DELETE FROM attendance WHERE student_id=? AND attendance_date=?',[$studentId,$date]);
    // Four seeded days plus this absence: 2 of 4 counted days present.
    return (int)$stats['total'] === 5 && (int)$stats['absent'] === 2 && $stats['rate'] === 50.0
        && $row['subject'] === 'ITEC 116';
});

// --- co-teachers ------------------------------------------------------------
$check('A co-teacher reaches the student and a stranger does not', function() use ($teacherId,$studentId) {
    query("INSERT INTO users (username,password_hash,role,display_name,must_change) VALUES ('coteacher','x','teacher','Co Teacher',0)");
    $coId = (int)db()->lastInsertId();
    query("INSERT INTO users (username,password_hash,role,display_name,must_change) VALUES ('stranger','x','teacher','Stranger',0)");
    $strangerId = (int)db()->lastInsertId();
    query('INSERT INTO student_teachers (student_id,teacher_id,is_adviser) VALUES (?,?,0)',[$studentId,$coId]);
    $result = teachesStudent($studentId,$coId) && !teachesStudent($studentId,$strangerId)
        && count(studentList($coId)) === 1 && count(studentList($strangerId)) === 0
        && count(classProgress($coId)) === 1 && count(classProgress($strangerId)) === 0;
    query('DELETE FROM student_teachers WHERE student_id=? AND teacher_id=?',[$studentId,$coId]);
    query('DELETE FROM users WHERE id IN (?,?)',[$coId,$strangerId]);
    return $result;
});
$check('The adviser is marked, and the team lists them first', function() use ($teacherId,$studentId) {
    query("INSERT INTO users (username,password_hash,role,display_name,must_change) VALUES ('second','x','teacher','Able Second',0)");
    $coId = (int)db()->lastInsertId();
    query('INSERT INTO student_teachers (student_id,teacher_id,is_adviser) VALUES (?,?,0)',[$studentId,$coId]);
    $team = teachersFor($studentId);
    $others = otherTeachers($studentId);
    query('DELETE FROM student_teachers WHERE student_id=? AND teacher_id=?',[$studentId,$coId]);
    query('DELETE FROM users WHERE id=?',[$coId]);
    return count($team) === 2 && (int)$team[0]['id'] === $teacherId && (int)$team[0]['is_adviser'] === 1
        && (int)$team[1]['is_adviser'] === 0 && !in_array($teacherId, array_map('intval', array_column($others,'id')), true);
});
$check('One teacher cannot be added to the same student twice', function() use ($teacherId,$studentId) {
    try { query('INSERT INTO student_teachers (student_id,teacher_id,is_adviser) VALUES (?,?,0)',[$studentId,$teacherId]); return false; }
    catch (PDOException $error) { return (int)($error->errorInfo[1] ?? 0) === 1062; }
});

// --- offline password recovery ---------------------------------------------
$issueReset = function(int $userId, int $by, string $expires = '+24 hour') {
    $code = bin2hex(random_bytes(16));
    query('INSERT INTO password_resets (code_hash,user_id,created_by,expires_at) VALUES (?,?,?,?)',
        [resetHash($code), $userId, $by, date('Y-m-d H:i:s', strtotime($expires))]);
    return $code;
};
// Mirrors the redeemReset action: claim an open code, then spend it.
$spendReset = function(string $code, string $username) {
    db()->beginTransaction();
    $reset = one('SELECT p.id,p.user_id FROM password_resets p JOIN users u ON u.id=p.user_id
        WHERE p.code_hash=? AND p.used_at IS NULL AND p.expires_at > NOW() AND u.username=? FOR UPDATE',
        [resetHash($code),$username]);
    if (!$reset) { db()->rollBack(); return false; }
    query('UPDATE users SET password_hash=?,must_change=0,auth_version=auth_version+1,totp_secret=NULL,totp_enabled=0 WHERE id=?',
        [password_hash('RecoveredPass!2026',PASSWORD_DEFAULT),(int)$reset['user_id']]);
    query('UPDATE password_resets SET used_at=NOW() WHERE id=? AND used_at IS NULL',[(int)$reset['id']]);
    db()->commit();
    return (int)$reset['user_id'];
};

$check('Only the hash of a recovery code is stored', function() use ($issueReset,$teacherId) {
    $code = $issueReset($teacherId,$teacherId);
    $stored = one('SELECT code_hash FROM password_resets WHERE code_hash=?',[resetHash($code)]);
    $plain = one('SELECT id FROM password_resets WHERE code_hash=?',[$code]);
    query('DELETE FROM password_resets WHERE code_hash=?',[resetHash($code)]);
    return $stored !== null && $plain === null && strlen($stored['code_hash']) === 64;
});
$check('A recovery code sets the password once, then is spent', function() use ($issueReset,$spendReset,$teacherId) {
    $code = $issueReset($teacherId,$teacherId);
    $first = $spendReset($code,'teacher');
    $second = $spendReset($code,'teacher');
    $account = one('SELECT password_hash,must_change FROM users WHERE id=?',[$teacherId]);
    query('DELETE FROM password_resets WHERE user_id=?',[$teacherId]);
    query("UPDATE users SET password_hash='\$2y\$12\$xnjLbn5srAfi3JLADg9aWuRIwik7POhrwR.wdDI.eyj2AI6HdP1Q2',must_change=1 WHERE id=?",[$teacherId]);
    return $first === $teacherId && $second === false
        && password_verify('RecoveredPass!2026',$account['password_hash']) && (int)$account['must_change'] === 0;
});
$check('An expired recovery code, and one for the wrong account, are refused', function() use ($issueReset,$spendReset,$teacherId) {
    $expired = $issueReset($teacherId,$teacherId,'-1 hour');
    $valid = $issueReset($teacherId,$teacherId);
    $result = $spendReset($expired,'teacher') === false && $spendReset($valid,'admin') === false;
    query('DELETE FROM password_resets WHERE user_id=?',[$teacherId]);
    return $result;
});
$check('Recovery clears the second factor as well', function() use ($issueReset,$spendReset,$teacherId) {
    $secret = newTotpSecret();
    query('UPDATE users SET totp_secret=?,totp_enabled=1 WHERE id=?',[$secret,$teacherId]);
    $code = $issueReset($teacherId,$teacherId);
    $spendReset($code,'teacher');
    $account = one('SELECT totp_secret,totp_enabled FROM users WHERE id=?',[$teacherId]);
    query('DELETE FROM password_resets WHERE user_id=?',[$teacherId]);
    query("UPDATE users SET password_hash='\$2y\$12\$xnjLbn5srAfi3JLADg9aWuRIwik7POhrwR.wdDI.eyj2AI6HdP1Q2',must_change=1 WHERE id=?",[$teacherId]);
    return $account['totp_secret'] === null && (int)$account['totp_enabled'] === 0;
});
$check('An unused code counts as open until it is used or expires', function() use ($issueReset,$spendReset,$teacherId) {
    $open = $issueReset($teacherId,$teacherId);
    $before = openResetCount($teacherId);
    $spendReset($open,'teacher');
    $after = openResetCount($teacherId);
    query('DELETE FROM password_resets WHERE user_id=?',[$teacherId]);
    query("UPDATE users SET password_hash='\$2y\$12\$xnjLbn5srAfi3JLADg9aWuRIwik7POhrwR.wdDI.eyj2AI6HdP1Q2',must_change=1 WHERE id=?",[$teacherId]);
    return $before === 1 && $after === 0;
});

// --- second factor ----------------------------------------------------------
$check('A secret is stored and verifies against its own code', function() use ($teacherId) {
    $secret = newTotpSecret();
    query('UPDATE users SET totp_secret=?,totp_enabled=1 WHERE id=?',[$secret,$teacherId]);
    $stored = one('SELECT totp_secret,totp_enabled FROM users WHERE id=?',[$teacherId]);
    query('UPDATE users SET totp_secret=NULL,totp_enabled=0 WHERE id=?',[$teacherId]);
    return $stored['totp_secret'] === $secret && (int)$stored['totp_enabled'] === 1
        && totpVerify($stored['totp_secret'], totpCode($secret));
});
$check('Two-factor is off for every seeded account', fn()=>
    (int)one('SELECT COUNT(*) n FROM users WHERE totp_enabled=1')['n'] === 0);

// --- upgrade path from the first release ----------------------------------
$check('A version 1 database upgrades all the way in place', function() use ($database,$dropFk) {
    $pdo = db();
    // Recreate what the first release left behind, newest changes first.
    // The unique keys lead with student_id, and so stand in as the index that
    // the student_id foreign key needs. A scaffold index holds that place while
    // each one is swapped, or InnoDB refuses the drop with error 1553.
    // grades: back to a free-text subject with no term.
    $pdo->exec('ALTER TABLE grades ADD INDEX tmp_student (student_id)');
    $pdo->exec('ALTER TABLE grades ADD COLUMN subject VARCHAR(100) NULL');
    $pdo->exec('UPDATE grades g JOIN subjects s ON s.id=g.subject_id SET g.subject=s.code');
    $dropFk('grades','subject_id'); $dropFk('grades','term_id');
    $pdo->exec('ALTER TABLE grades DROP INDEX uq_grade');
    $pdo->exec('ALTER TABLE grades DROP COLUMN subject_id, DROP COLUMN term_id');
    $pdo->exec('ALTER TABLE grades MODIFY subject VARCHAR(100) NOT NULL');
    $pdo->exec('ALTER TABLE grades ADD UNIQUE KEY uq_grade (student_id, subject, period)');
    $pdo->exec('ALTER TABLE grades DROP INDEX tmp_student');
    // attendance: whole-day only, no term.
    $pdo->exec('ALTER TABLE attendance ADD INDEX tmp_student (student_id)');
    $dropFk('attendance','subject_id'); $dropFk('attendance','term_id');
    $pdo->exec('DELETE FROM attendance WHERE subject_id IS NOT NULL');
    $pdo->exec('ALTER TABLE attendance DROP INDEX uq_attendance');
    $pdo->exec('ALTER TABLE attendance DROP INDEX idx_attendance_term');
    $pdo->exec('ALTER TABLE attendance DROP COLUMN subject_key, DROP COLUMN subject_id, DROP COLUMN term_id');
    $pdo->exec('ALTER TABLE attendance ADD UNIQUE KEY uq_attendance (student_id, attendance_date)');
    $pdo->exec('ALTER TABLE attendance DROP INDEX tmp_student');
    $pdo->exec('DROP TABLE IF EXISTS password_resets');
    $pdo->exec('DROP TABLE IF EXISTS student_teachers');
    $pdo->exec('DROP TABLE IF EXISTS subjects');
    $pdo->exec('DROP TABLE IF EXISTS terms');
    $pdo->exec('ALTER TABLE users DROP COLUMN totp_secret, DROP COLUMN totp_enabled');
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
        && (int)one('SELECT COUNT(*) n FROM students')['n'] === 1
        // The newer tables are rebuilt, the old free-text subjects become real
        // subject rows, and every record joins the term that was created for it.
        && (bool)$pdo->query("SHOW TABLES LIKE 'terms'")->fetch()
        && (bool)$pdo->query("SHOW TABLES LIKE 'subjects'")->fetch()
        && (bool)$pdo->query("SHOW TABLES LIKE 'student_teachers'")->fetch()
        && (bool)$pdo->query("SHOW TABLES LIKE 'password_resets'")->fetch()
        && one("SHOW COLUMNS FROM users LIKE 'totp_enabled'") !== null
        && one("SHOW COLUMNS FROM grades LIKE 'subject'") === null
        && (int)one('SELECT COUNT(*) n FROM subjects')['n'] === 2
        && (int)one("SELECT COUNT(*) n FROM subjects WHERE code='ITEC 116'")['n'] === 1
        && (int)one('SELECT COUNT(*) n FROM terms WHERE is_active=1')['n'] === 1
        && (int)one('SELECT COUNT(*) n FROM grades WHERE term_id IS NULL')['n'] === 0
        && (int)one('SELECT COUNT(*) n FROM attendance WHERE term_id IS NULL')['n'] === 0
        // The single teacher becomes the adviser on the team table.
        && (int)one('SELECT COUNT(*) n FROM student_teachers WHERE is_adviser=1')['n'] === 1;
});

$server->exec("DROP DATABASE `$database`");

foreach ($checks as $name => $pass) echo ($pass ? 'PASS' : 'FAIL')." - $name\n";
echo count(array_filter($checks)).' of '.count($checks)." database checks passed.\n";
exit(in_array(false, $checks, true) ? 1 : 0);
