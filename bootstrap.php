<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Manila');

require __DIR__.'/install.php';

// Browser protections complement (but never replace) server-side authorization.
header('Content-Type: text/html; charset=UTF-8');
header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: DENY');
header('Referrer-Policy: no-referrer');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header("Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; img-src 'self'; font-src 'self'; connect-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'");
$https = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
if ($https) header('Strict-Transport-Security: max-age=31536000');
ini_set('session.use_strict_mode', '1');
ini_set('session.use_only_cookies', '1');
session_name('campus_monitor_session');
$cookiePath = rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/')), '/') . '/';
session_set_cookie_params(['lifetime'=>0,'path'=>$cookiePath,'secure'=>$https,'httponly'=>true,'samesite'=>'Lax']);
session_start();

function clearSession(): void {
    $_SESSION = [];
    session_regenerate_id(true);
}
if (isset($_SESSION['userId']) && time() - (int)($_SESSION['lastActivity'] ?? 0) > 1800) {
    clearSession();
    $_SESSION['flash'] = ['type'=>'error','message'=>'Your session expired. Please sign in again.'];
}
if (isset($_SESSION['userId'])) $_SESSION['lastActivity'] = time();
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));

// Escape all dynamic values before printing them in HTML.
function e(mixed $value): string { return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
function csrfField(): string { return '<input type="hidden" name="csrf" value="'.e($_SESSION['csrf']).'">'; }
function redirect(string $page = 'dashboard', array $params = []): never {
    header('Location: index.php?'.http_build_query(['page'=>$page]+$params), true, 303); exit;
}
function flash(string $message, string $type = 'success'): void { $_SESSION['flash'] = compact('message','type'); }
// Where each role starts. Administrators are limited to teacher invites.
function homePage(?array $user): string { return ($user['role'] ?? '') === 'admin' ? 'invites' : 'dashboard'; }
function abortRequest(int $status, string $message): never {
    http_response_code($status);
    echo '<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Request error</title><link rel="stylesheet" href="style.css"><main class="error-page panel"><h1>Request error</h1><p>'.e($message).'</p><a class="btn" href="index.php">Return to the system</a></main></html>'; exit;
}
set_exception_handler(function(Throwable $error): void {
    // Never expose SQL statements, stack traces or credentials to the browser.
    error_log('Student monitor: '.get_class($error).' code '.$error->getCode().' at '.$error->getFile().':'.$error->getLine());
    abortRequest(500, 'The system could not complete your request. Check the database connection or contact your administrator.');
});
function db(): PDO {
    static $pdo;
    if (!$pdo) {
        // Creates the database and schema on first use when they do not exist yet.
        $pdo = connectDatabase(require __DIR__.'/config.php');
        ensureSchema($pdo);
    }
    return $pdo;
}
function query(string $sql, array $params = []): PDOStatement { $stmt = db()->prepare($sql); $stmt->execute($params); return $stmt; }
function one(string $sql, array $params = []): ?array { return query($sql,$params)->fetch() ?: null; }
function all(string $sql, array $params = []): array { return query($sql,$params)->fetchAll(); }
function currentUser(): ?array {
    if (!isset($_SESSION['userId'])) return null;
    $user = one('SELECT id, username, role, display_name, must_change, auth_version, totp_enabled FROM users WHERE id = ?', [$_SESSION['userId']]);
    if (!$user || (int)$user['auth_version'] !== (int)($_SESSION['authVersion'] ?? -1)) { clearSession(); redirect('login'); }
    return $user;
}
function requireRole(?array $user, string $role): void {
    if (!$user) abortRequest(401,'Sign in to continue.');
    if ($user['role'] !== $role) abortRequest(403,'You do not have permission to perform this action.');
}
function post(string $key): string { $value = $_POST[$key] ?? ''; return is_string($value) ? $value : ''; }
function param(string $key): string { $value = $_GET[$key] ?? ''; return is_string($value) ? $value : ''; }
function textField(string $key, int $max, string $label): string {
    $v = trim(post($key));
    if ($v === '' || preg_match('//u', $v) !== 1 || strlen($v) > $max || preg_match('/[\x00-\x1F\x7F]/', $v)) throw new DomainException("Enter a valid $label (maximum $max bytes).");
    return $v;
}
// Monitoring policy. Late counts as attendance; Excused is left out of the rate.
const ATTENDANCE_STATUSES = ['Present','Late','Absent','Excused'];
const PRESENT_STATUSES = ['Present','Late'];
const GRADE_PERIODS = ['Prelim','Midterm','Final'];
const GRADE_WEIGHTS = ['Prelim'=>30,'Midterm'=>30,'Final'=>40];
const PASSING_GRADE = 75.0;
// Teacher invites: a one-time code, valid for a week, never stored in the clear.
const INVITE_TTL_DAYS = 7;
const INVITE_MAX_OPEN = 20;
const REGISTER_ATTEMPT_LIMIT = 10;
const RISK_RATE = 80.0;
const RISK_AVERAGE = 75.0;
// Offline password recovery: the administrator issues a code, the user spends it.
const RESET_TTL_HOURS = 24;
const RESET_ATTEMPT_LIMIT = 10;
// Second factor. A 160-bit base32 secret, 30-second steps, one step of drift
// allowed either way so a slightly wrong clock still works.
const TOTP_PERIOD = 30;
const TOTP_DIGITS = 6;
const TOTP_DRIFT = 1;
const TOTP_ISSUER = 'ClassTrack';
// Bulk import: a hard ceiling on the file and the number of rows in it.
const IMPORT_MAX_BYTES = 262144;
const IMPORT_MAX_ROWS = 500;
const SEMESTERS = ['1st','2nd','Summer'];

// Codes are shown as 32 hex characters; spaces and dashes typed by hand are ignored.
function normalizeInviteCode(string $value): string {
    return strtolower(preg_replace('/[\s-]+/', '', $value) ?? '');
}
function validInviteCode(string $value): bool {
    return preg_match('/\A[0-9a-f]{32}\z/', normalizeInviteCode($value)) === 1;
}
function inviteHash(string $value): string { return hash('sha256', normalizeInviteCode($value)); }

// Reserves one throttle attempt for a key and returns the count in the current
// 15-minute window. Shared by sign-in and teacher registration.
function reserveAttempt(string $key): int {
    query('INSERT INTO login_limits (limit_key,attempts,window_start) VALUES (?,1,NOW()) ON DUPLICATE KEY UPDATE attempts=IF(window_start < NOW()-INTERVAL 15 MINUTE,1,attempts+1),window_start=IF(window_start < NOW()-INTERVAL 15 MINUTE,NOW(),window_start)',[$key]);
    return (int)one('SELECT attempts FROM login_limits WHERE limit_key=?',[$key])['attempts'];
}

function requestIsLocal(): bool {
    return in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1','::1'], true);
}

function invitesFor(int $teacherId): array {
    return all("SELECT i.id,i.created_at,i.expires_at,i.used_at,u.display_name used_by_name,
            (i.used_by IS NULL AND i.expires_at > NOW()) still_open
        FROM teacher_invites i LEFT JOIN users u ON u.id=i.used_by
        WHERE i.created_by=? ORDER BY i.created_at DESC LIMIT 50",[$teacherId]);
}

function openInviteCount(int $teacherId): int {
    return (int)one('SELECT COUNT(*) n FROM teacher_invites WHERE created_by=? AND used_by IS NULL AND expires_at > NOW()',[$teacherId])['n'];
}

// ---------------------------------------------------------------- terms
// Every attendance record and grade belongs to a school year and semester.
// The teacher picks which one they are working in; it is kept in the session.

function termList(): array {
    return all("SELECT id,school_year,semester,is_active FROM terms
        ORDER BY school_year DESC, FIELD(semester,'Summer','2nd','1st') DESC");
}
function termLabel(?array $term): string {
    return $term ? $term['school_year'].'  '.$term['semester'].' sem' : 'All terms';
}
function activeTerm(): ?array {
    return one('SELECT id,school_year,semester,is_active FROM terms WHERE is_active=1 ORDER BY id LIMIT 1')
        ?? one('SELECT id,school_year,semester,is_active FROM terms ORDER BY id LIMIT 1');
}
function findTerm(int $id): ?array {
    return $id > 0 ? one('SELECT id,school_year,semester,is_active FROM terms WHERE id=?',[$id]) : null;
}
// The term the current request works in. 0 means "every term", which the
// history views allow but every write refuses.
function currentTermId(): int {
    if (isset($_SESSION['termId'])) return (int)$_SESSION['termId'];
    $active = activeTerm();
    $_SESSION['termId'] = $active ? (int)$active['id'] : 0;
    return (int)$_SESSION['termId'];
}
// The term a write lands in: never "all terms", and never a term that is gone.
function writeTermId(): int {
    $id = currentTermId();
    if ($id > 0 && findTerm($id)) return $id;
    $active = activeTerm();
    if (!$active) throw new DomainException('Create a school year and semester before recording anything.');
    $_SESSION['termId'] = (int)$active['id'];
    return (int)$active['id'];
}
function validSchoolYear(string $value): bool {
    if (preg_match('/\A(\d{4})-(\d{4})\z/', $value, $m) !== 1) return false;
    return (int)$m[2] === (int)$m[1] + 1 && (int)$m[1] >= 1990 && (int)$m[1] <= 2100;
}

// --------------------------------------------------------------- subjects
// A real list with units, so the overall mark is a unit-weighted GWA.

function subjectList(): array {
    return all('SELECT id,code,title,units FROM subjects ORDER BY code');
}
function findSubject(int $id): ?array {
    return $id > 0 ? one('SELECT id,code,title,units FROM subjects WHERE id=?',[$id]) : null;
}
function subjectByCode(string $code): ?array {
    return one('SELECT id,code,title,units FROM subjects WHERE code=?',[$code]);
}
function validSubjectCode(string $value): bool {
    return preg_match('/\A[A-Za-z0-9][A-Za-z0-9 .\-]{1,19}\z/', $value) === 1;
}
function validUnits(string $value): bool {
    return preg_match('/\A\d{1,2}(?:\.\d)?\z/', $value) === 1 && (float)$value > 0 && (float)$value <= 12;
}

// ------------------------------------------------------- teacher access
// A student may be held by several teachers. students.teacher_id names the
// adviser; student_teachers says who else may see and edit the record.

function teachersFor(int $studentId): array {
    return all('SELECT u.id,u.display_name,u.username,st.is_adviser
        FROM student_teachers st JOIN users u ON u.id=st.teacher_id
        WHERE st.student_id=? ORDER BY st.is_adviser DESC, u.display_name',[$studentId]);
}
function teachesStudent(int $studentId, int $teacherId): bool {
    return (bool)one('SELECT 1 x FROM student_teachers WHERE student_id=? AND teacher_id=?',[$studentId,$teacherId]);
}
// Every teacher but the ones already on this student, for the add-a-colleague picker.
function otherTeachers(int $studentId): array {
    return all("SELECT id,display_name,username FROM users
        WHERE role='teacher' AND id NOT IN (SELECT teacher_id FROM student_teachers WHERE student_id=?)
        ORDER BY display_name",[$studentId]);
}

function validPassword(string $value): bool { return strlen($value)>=12 && strlen($value)<=72 && !str_contains($value, "\0"); }
function validStudentNumber(string $value): bool { return preg_match('/\A[A-Za-z0-9_-]{3,32}\z/', $value) === 1; }
function intId(string $value): int {
    $id = filter_var($value, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
    if ($id === false) throw new DomainException('Select a valid student.'); return $id;
}
function validDate(string $value): bool {
    $date = DateTimeImmutable::createFromFormat('!Y-m-d',$value);
    return $date !== false && $date->format('Y-m-d') === $value && $value >= '1900-01-01' && $value <= date('Y-m-d');
}
function validGrade(string $value): bool { return preg_match('/\A(?:\d{1,3})(?:\.\d{1,2})?\z/', $value) === 1 && (float)$value <= 100; }
// Access is membership in student_teachers, not a match on students.teacher_id,
// so a co-teacher reaches the same record and nobody else does.
function ownedStudent(int $studentId, int $teacherId): array {
    $student = one('SELECT s.*, u.display_name, u.username, st.is_adviser
        FROM students s JOIN users u ON u.id=s.user_id
        JOIN student_teachers st ON st.student_id=s.id AND st.teacher_id=?
        WHERE s.id=?', [$teacherId,$studentId]);
    if (!$student) abortRequest(404,'Student record not found.'); return $student;
}
// Deleting a student, and changing who teaches them, stay with the adviser.
function advisedStudent(int $studentId, int $teacherId): array {
    $student = ownedStudent($studentId,$teacherId);
    if (!(int)$student['is_adviser']) abortRequest(403,'Only the adviser can do that for this student.');
    return $student;
}
function studentProfile(int $userId): array {
    $student = one('SELECT s.*, u.display_name FROM students s JOIN users u ON u.id=s.user_id WHERE s.user_id=?', [$userId]);
    if (!$student) abortRequest(404,'Your student profile is not available. Contact your teacher.'); return $student;
}
function studentList(int $teacherId): array {
    return all('SELECT s.*,u.display_name,st.is_adviser FROM students s
        JOIN users u ON u.id=s.user_id
        JOIN student_teachers st ON st.student_id=s.id AND st.teacher_id=?
        ORDER BY s.section,u.display_name',[$teacherId]);
}
// A term id of 0 reads every term; any other value narrows to that one.
function termClause(int $termId, array &$params, string $alias = ''): string {
    if ($termId <= 0) return '';
    $params[] = $termId;
    return ' AND '.($alias ? $alias.'.' : '').'term_id = ?';
}

function summary(int $studentId, int $termId = 0): array {
    $params = [$studentId];
    $where = termClause($termId,$params);
    $a = one("SELECT COUNT(*) total,
            COALESCE(SUM(status IN ('Present','Late')),0) present,
            COALESCE(SUM(status='Late'),0) late,
            COALESCE(SUM(status='Absent'),0) absent,
            COALESCE(SUM(status='Excused'),0) excused
        FROM attendance WHERE student_id=?$where",$params);
    $params = [$studentId];
    $where = termClause($termId,$params);
    $g = one("SELECT COUNT(*) grade_count, AVG(grade) average FROM grades WHERE student_id=?$where",$params);
    $counted = (int)$a['total'] - (int)$a['excused'];
    $subjects = subjectBreakdown(gradeRows($studentId,$termId));
    return $a+$g+[
        'counted'  => $counted,
        'rate'     => $counted ? round(100*(int)$a['present']/$counted,1) : null,
        'weighted' => weightedOverall($subjects),
        'subjects' => $subjects,
    ];
}

function gradeRows(int $studentId, int $termId = 0): array {
    $params = [$studentId];
    $where = termClause($termId,$params,'g');
    return all("SELECT sub.code subject, sub.title subject_title, sub.units, sub.id subject_id,
            g.period, g.grade, g.term_id
        FROM grades g JOIN subjects sub ON sub.id=g.subject_id
        WHERE g.student_id=?$where
        ORDER BY sub.code, FIELD(g.period,'Prelim','Midterm','Final')",$params);
}

// One row per subject: the period grades, the weighted mark and its remark.
// Missing periods are renormalised, so a partial subject reads as provisional.
function subjectBreakdown(array $rows): array {
    $subjects = [];
    foreach ($rows as $row) {
        $subjects[$row['subject']]['periods'][$row['period']] = (float)$row['grade'];
        $subjects[$row['subject']]['units'] = (float)($row['units'] ?? 3.0);
        $subjects[$row['subject']]['title'] = (string)($row['subject_title'] ?? $row['subject']);
    }
    foreach ($subjects as $name => $subject) {
        $weight = 0; $total = 0.0;
        foreach (GRADE_WEIGHTS as $period => $periodWeight) {
            if (!isset($subject['periods'][$period])) continue;
            $weight += $periodWeight;
            $total += $subject['periods'][$period] * $periodWeight;
        }
        $complete = $weight === array_sum(GRADE_WEIGHTS);
        $mark = $weight ? round($total/$weight, 2) : null;
        $subjects[$name] = [
            'periods'  => $subject['periods'],
            'units'    => $subject['units'],
            'title'    => $subject['title'],
            'weighted' => $mark,
            'complete' => $complete,
            'remark'   => $mark === null ? '-' : (!$complete ? 'Provisional' : ($mark >= PASSING_GRADE ? 'Passed' : 'Failed')),
        ];
    }
    ksort($subjects);
    return $subjects;
}

// The general weighted average: each subject's mark carries its own units, so
// a 5-unit subject counts more than a 1-unit one.
function weightedOverall(array $subjects): ?float {
    $units = 0.0; $total = 0.0;
    foreach ($subjects as $subject) {
        if ($subject['weighted'] === null) continue;
        $subjectUnits = (float)($subject['units'] ?? 3.0);
        if ($subjectUnits <= 0) continue;
        $units += $subjectUnits;
        $total += $subject['weighted'] * $subjectUnits;
    }
    return $units > 0 ? round($total/$units, 2) : null;
}

function totalUnits(array $subjects): float {
    $units = 0.0;
    foreach ($subjects as $subject) if ($subject['weighted'] !== null) $units += (float)($subject['units'] ?? 3.0);
    return $units;
}

function attendanceRows(int $studentId, string $from = '', string $to = '', int $termId = 0): array {
    $sql = 'SELECT a.attendance_date,a.status,a.subject_id,sub.code subject
        FROM attendance a LEFT JOIN subjects sub ON sub.id=a.subject_id
        WHERE a.student_id=?';
    $params = [$studentId];
    $sql .= termClause($termId,$params,'a');
    if ($from !== '') { $sql .= ' AND a.attendance_date >= ?'; $params[] = $from; }
    if ($to !== '') { $sql .= ' AND a.attendance_date <= ?'; $params[] = $to; }
    return all($sql.' ORDER BY a.attendance_date DESC, sub.code IS NOT NULL, sub.code', $params);
}

// Per-student attendance and grade aggregates for one teacher, behind the class
// overview and the at-risk list. Two grouped queries, merged by student id.
function classProgress(int $teacherId, int $termId = 0): array {
    $params = [$teacherId];
    $join = $termId > 0 ? ' AND a.term_id = ?' : '';
    if ($termId > 0) $params[] = $termId;
    $rows = all("SELECT s.id, s.student_number, s.section, u.display_name, st.is_adviser,
            COUNT(a.id) recorded,
            COALESCE(SUM(a.status IN ('Present','Late')),0) present,
            COALESCE(SUM(a.status='Excused'),0) excused
        FROM students s JOIN users u ON u.id=s.user_id
        JOIN student_teachers st ON st.student_id=s.id AND st.teacher_id=?
        LEFT JOIN attendance a ON a.student_id=s.id$join
        GROUP BY s.id, s.student_number, s.section, u.display_name, st.is_adviser
        ORDER BY s.section, u.display_name",$params);
    // The class average is unit-weighted per student, so it is built from the
    // per-subject breakdown rather than a plain AVG() over grade rows.
    $params = [$teacherId];
    $where = $termId > 0 ? ' AND g.term_id = ?' : '';
    if ($termId > 0) $params[] = $termId;
    $byStudent = [];
    foreach (all("SELECT g.student_id, sub.code subject, sub.title subject_title, sub.units,
                g.period, g.grade
            FROM grades g
            JOIN subjects sub ON sub.id=g.subject_id
            JOIN student_teachers st ON st.student_id=g.student_id AND st.teacher_id=?
            WHERE 1=1 $where",$params) as $row) {
        $byStudent[(int)$row['student_id']][] = $row;
    }
    foreach ($rows as $index => $row) {
        $id = (int)$row['id'];
        $counted = (int)$row['recorded'] - (int)$row['excused'];
        $subjects = isset($byStudent[$id]) ? subjectBreakdown($byStudent[$id]) : [];
        $average = weightedOverall($subjects);
        $rate = $counted ? round(100*(int)$row['present']/$counted, 1) : null;
        $rows[$index] += [
            'counted'        => $counted,
            'rate'           => $rate,
            'average'        => $average,
            'units'          => totalUnits($subjects),
            'grade_count'    => count($byStudent[$id] ?? []),
            'low_attendance' => $rate !== null && $rate < RISK_RATE,
            'low_grades'     => $average !== null && $average < RISK_AVERAGE,
        ];
    }
    return $rows;
}

function atRisk(array $progress): array {
    return array_values(array_filter($progress, fn($row)=>$row['low_attendance'] || $row['low_grades']));
}

function classTotals(array $progress): array {
    $rates = array_filter(array_column($progress,'rate'), fn($rate)=>$rate !== null);
    $averages = array_filter(array_column($progress,'average'), fn($average)=>$average !== null);
    return [
        'students' => count($progress),
        'rate'     => $rates ? round(array_sum($rates)/count($rates), 1) : null,
        'average'  => $averages ? round(array_sum($averages)/count($averages), 2) : null,
        'at_risk'  => count(atRisk($progress)),
    ];
}

// Records who changed a record and what it held before, inside the caller's
// transaction. An unchanged value is not logged.
function audit(int $actorId, ?int $studentId, string $type, string $key, ?string $old, ?string $new, ?string $label = null): void {
    if ($old === $new) return;
    $trim = fn(?string $value)=>$value === null ? null : mb_substr($value, 0, 120);
    query('INSERT INTO record_audit (actor_id,student_id,student_label,record_type,record_key,old_value,new_value) VALUES (?,?,?,?,?,?,?)',
        [$actorId, $studentId, $label === null ? null : mb_substr($label, 0, 160), $type, mb_substr($key, 0, 120), $trim($old), $trim($new)]);
}

// A readable stand-in for a student, kept on every entry so the history still
// makes sense after the student record itself is deleted.
function studentLabel(array $student): string {
    return ($student['display_name'] ?? 'Unknown').' ('.($student['student_number'] ?? '?').')';
}

function auditTrail(int $studentId, int $limit = 20): array {
    $limit = max(1, min(100, $limit));
    return all("SELECT r.record_type,r.record_key,r.old_value,r.new_value,r.created_at,u.display_name actor
        FROM record_audit r JOIN users u ON u.id=r.actor_id
        WHERE r.student_id=? ORDER BY r.created_at DESC, r.id DESC LIMIT $limit",[$studentId]);
}

// Removes a student and everything attached, in foreign-key order, and leaves
// one audit entry naming what was deleted. The caller owns the transaction.
function deleteStudentRecords(int $actorId, array $student): array {
    $studentId = (int)$student['id'];
    $counts = [
        'attendance' => query('DELETE FROM attendance WHERE student_id=?',[$studentId])->rowCount(),
        'grades' => query('DELETE FROM grades WHERE student_id=?',[$studentId])->rowCount(),
    ];
    // The change history survives: its student_id becomes NULL by foreign key.
    audit($actorId, $studentId, 'profile', 'deleted',
        $student['display_name'].' / '.$student['student_number'].' / '.$student['section'], null, studentLabel($student));
    // Co-teacher rows go with the student (ON DELETE CASCADE would also do it,
    // but removing them first keeps the order explicit).
    query('DELETE FROM student_teachers WHERE student_id=?',[$studentId]);
    query('DELETE FROM students WHERE id=? AND teacher_id=?',[$studentId,(int)$student['teacher_id']]);
    query('DELETE FROM users WHERE id=? AND role=?',[(int)$student['user_id'],'student']);
    return $counts;
}

// Spreadsheets treat a leading =, +, - or @ as a formula, so those are quoted.
function csvCell(string $value): string {
    $value = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);
    if ($value !== '' && str_contains("=+-@\t\r", $value[0])) $value = "'".$value;
    return '"'.str_replace('"', '""', $value).'"';
}

function csvRow(array $cells): string {
    return implode(',', array_map(fn($cell)=>csvCell((string)$cell), $cells))."\r\n";
}

// ------------------------------------------------- second factor (TOTP)
// RFC 6238 time-based codes, verified against any authenticator app. Pure PHP:
// it is a base32 secret, an HMAC-SHA1 of the time step, and a dynamic truncation.

const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

function base32Encode(string $bytes): string {
    $bits = ''; $out = '';
    foreach (str_split($bytes) as $byte) $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
    foreach (str_split($bits, 5) as $chunk) {
        $out .= BASE32_ALPHABET[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
    }
    return $out;
}

function base32Decode(string $value): string {
    $value = strtoupper(preg_replace('/[^A-Za-z2-7]/', '', $value) ?? '');
    $bits = '';
    foreach (str_split($value) as $char) {
        $index = strpos(BASE32_ALPHABET, $char);
        if ($index === false) return '';
        $bits .= str_pad(decbin($index), 5, '0', STR_PAD_LEFT);
    }
    $out = '';
    foreach (str_split($bits, 8) as $chunk) {
        if (strlen($chunk) === 8) $out .= chr(bindec($chunk));
    }
    return $out;
}

function newTotpSecret(): string { return base32Encode(random_bytes(20)); }

function validTotpSecret(string $value): bool {
    return preg_match('/\A[A-Z2-7]{16,64}\z/', $value) === 1 && base32Decode($value) !== '';
}

// The code for one 30-second step. $step defaults to the current one.
function totpCode(string $secret, ?int $step = null): string {
    $key = base32Decode($secret);
    if ($key === '') return '';
    $step ??= intdiv(time(), TOTP_PERIOD);
    $hash = hash_hmac('sha1', pack('J', $step), $key, true);
    $offset = ord($hash[19]) & 0x0f;
    $value = ((ord($hash[$offset]) & 0x7f) << 24) | (ord($hash[$offset+1]) << 16)
        | (ord($hash[$offset+2]) << 8) | ord($hash[$offset+3]);
    return str_pad((string)($value % (10 ** TOTP_DIGITS)), TOTP_DIGITS, '0', STR_PAD_LEFT);
}

// Accepts the current step and one either side, so a slightly wrong clock
// still works. Compared in constant time.
function totpVerify(string $secret, string $code): bool {
    $code = preg_replace('/\s+/', '', $code) ?? '';
    if (preg_match('/\A\d{'.TOTP_DIGITS.'}\z/', $code) !== 1 || !validTotpSecret($secret)) return false;
    $now = intdiv(time(), TOTP_PERIOD);
    $ok = false;
    for ($drift = -TOTP_DRIFT; $drift <= TOTP_DRIFT; $drift++) {
        // No early return: every step is compared, so timing says nothing.
        if (hash_equals(totpCode($secret, $now + $drift), $code)) $ok = true;
    }
    return $ok;
}

// The otpauth:// string an authenticator app scans or accepts as text.
function totpUri(string $username, string $secret): string {
    return 'otpauth://totp/'.rawurlencode(TOTP_ISSUER.':'.$username)
        .'?secret='.$secret.'&issuer='.rawurlencode(TOTP_ISSUER)
        .'&algorithm=SHA1&digits='.TOTP_DIGITS.'&period='.TOTP_PERIOD;
}

// --------------------------------------------- offline password recovery
// Same shape as an invite code: 32 hex characters, shown once, stored only as
// a SHA-256, single use, and it expires.

function resetHash(string $value): string { return hash('sha256', normalizeInviteCode($value)); }
function validResetCode(string $value): bool { return validInviteCode($value); }

function openResetCount(int $userId): int {
    return (int)one('SELECT COUNT(*) n FROM password_resets WHERE user_id=? AND used_at IS NULL AND expires_at > NOW()',[$userId])['n'];
}

function recentResets(int $limit = 50): array {
    $limit = max(1, min(100, $limit));
    return all("SELECT p.id,p.created_at,p.expires_at,p.used_at,u.username,u.display_name,u.role,
            (p.used_at IS NULL AND p.expires_at > NOW()) still_open
        FROM password_resets p JOIN users u ON u.id=p.user_id
        ORDER BY p.created_at DESC LIMIT $limit");
}

// Accounts the administrator may issue a recovery code for. Students are left
// out: their own teacher resets them from the Students page.
function recoverableAccounts(): array {
    return all("SELECT id,username,display_name,role FROM users
        WHERE role IN ('teacher','admin') ORDER BY role,display_name");
}

// --------------------------------------------------------- bulk import
// Parses an uploaded CSV into rows keyed by the header, with the size and row
// count capped before anything touches the database.

function parseCsv(string $text, array $required): array {
    if (strlen($text) > IMPORT_MAX_BYTES) throw new DomainException('That file is larger than 256 KB.');
    // Strip a UTF-8 byte-order mark, which Excel writes and str_getcsv does not expect.
    if (str_starts_with($text, "\xEF\xBB\xBF")) $text = substr($text, 3);
    if (preg_match('//u', $text) !== 1) throw new DomainException('The file must be UTF-8 text.');
    $lines = preg_split('/\r\n|\r|\n/', trim($text)) ?: [];
    $lines = array_values(array_filter($lines, fn($line)=>trim($line) !== ''));
    if (count($lines) < 2) throw new DomainException('The file needs a header row and at least one row of data.');
    if (count($lines) - 1 > IMPORT_MAX_ROWS) throw new DomainException('That file has more than '.IMPORT_MAX_ROWS.' rows.');
    $header = array_map(fn($name)=>strtolower(trim((string)$name)), str_getcsv(array_shift($lines)));
    foreach ($required as $column) {
        if (!in_array($column, $header, true)) throw new DomainException("The header row must include \"$column\".");
    }
    $rows = [];
    foreach ($lines as $index => $line) {
        $cells = str_getcsv($line);
        if (count($cells) > count($header)) throw new DomainException('Row '.($index+2).' has more columns than the header.');
        $row = [];
        foreach ($header as $position => $name) {
            if ($name === '') continue;
            $row[$name] = trim((string)($cells[$position] ?? ''));
        }
        $row['_line'] = $index + 2;
        $rows[] = $row;
    }
    return $rows;
}

// The uploaded file, checked before it is read. Returns its contents.
function uploadedCsv(string $field): string {
    $file = $_FILES[$field] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        throw new DomainException('Choose a CSV file to upload.');
    }
    if ($file['error'] !== UPLOAD_ERR_OK) throw new DomainException('The upload did not complete. Try a smaller file.');
    if ((int)$file['size'] > IMPORT_MAX_BYTES) throw new DomainException('That file is larger than 256 KB.');
    if (!is_uploaded_file($file['tmp_name'])) throw new DomainException('That file was not uploaded correctly.');
    $text = (string)file_get_contents($file['tmp_name']);
    // The file is never stored: it is read here and the temporary copy goes away.
    return $text;
}
