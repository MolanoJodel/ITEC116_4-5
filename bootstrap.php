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
    $user = one('SELECT id, username, role, display_name, must_change, auth_version FROM users WHERE id = ?', [$_SESSION['userId']]);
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
function ownedStudent(int $studentId, int $teacherId): array {
    $student = one('SELECT s.*, u.display_name, u.username FROM students s JOIN users u ON u.id=s.user_id WHERE s.id=? AND s.teacher_id=?', [$studentId,$teacherId]);
    if (!$student) abortRequest(404,'Student record not found.'); return $student;
}
function studentProfile(int $userId): array {
    $student = one('SELECT s.*, u.display_name FROM students s JOIN users u ON u.id=s.user_id WHERE s.user_id=?', [$userId]);
    if (!$student) abortRequest(404,'Your student profile is not available. Contact your teacher.'); return $student;
}
function studentList(int $teacherId): array {
    return all('SELECT s.*,u.display_name FROM students s JOIN users u ON u.id=s.user_id WHERE s.teacher_id=? ORDER BY s.section,u.display_name',[$teacherId]);
}
function summary(int $studentId): array {
    $a = one("SELECT COUNT(*) total,
            COALESCE(SUM(status IN ('Present','Late')),0) present,
            COALESCE(SUM(status='Late'),0) late,
            COALESCE(SUM(status='Absent'),0) absent,
            COALESCE(SUM(status='Excused'),0) excused
        FROM attendance WHERE student_id=?",[$studentId]);
    $g = one('SELECT COUNT(*) grade_count, AVG(grade) average FROM grades WHERE student_id=?',[$studentId]);
    $counted = (int)$a['total'] - (int)$a['excused'];
    $subjects = subjectBreakdown(all('SELECT subject,period,grade FROM grades WHERE student_id=?',[$studentId]));
    return $a+$g+[
        'counted'  => $counted,
        'rate'     => $counted ? round(100*(int)$a['present']/$counted,1) : null,
        'weighted' => weightedOverall($subjects),
        'subjects' => $subjects,
    ];
}

// One row per subject: the period grades, the weighted mark and its remark.
// Missing periods are renormalised, so a partial subject reads as provisional.
function subjectBreakdown(array $rows): array {
    $subjects = [];
    foreach ($rows as $row) $subjects[$row['subject']]['periods'][$row['period']] = (float)$row['grade'];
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
            'weighted' => $mark,
            'complete' => $complete,
            'remark'   => $mark === null ? '-' : (!$complete ? 'Provisional' : ($mark >= PASSING_GRADE ? 'Passed' : 'Failed')),
        ];
    }
    ksort($subjects);
    return $subjects;
}

function weightedOverall(array $subjects): ?float {
    $marks = array_filter(array_column($subjects,'weighted'), fn($mark)=>$mark !== null);
    return $marks ? round(array_sum($marks)/count($marks), 2) : null;
}

function attendanceRows(int $studentId, string $from = '', string $to = ''): array {
    $sql = 'SELECT attendance_date,status FROM attendance WHERE student_id=?';
    $params = [$studentId];
    if ($from !== '') { $sql .= ' AND attendance_date >= ?'; $params[] = $from; }
    if ($to !== '') { $sql .= ' AND attendance_date <= ?'; $params[] = $to; }
    return all($sql.' ORDER BY attendance_date DESC', $params);
}

// Per-student attendance and grade aggregates for one teacher, behind the class
// overview and the at-risk list. Two grouped queries, merged by student id.
function classProgress(int $teacherId): array {
    $rows = all("SELECT s.id, s.student_number, s.section, u.display_name,
            COUNT(a.id) recorded,
            COALESCE(SUM(a.status IN ('Present','Late')),0) present,
            COALESCE(SUM(a.status='Excused'),0) excused
        FROM students s JOIN users u ON u.id=s.user_id
        LEFT JOIN attendance a ON a.student_id=s.id
        WHERE s.teacher_id=? GROUP BY s.id, s.student_number, s.section, u.display_name
        ORDER BY s.section, u.display_name",[$teacherId]);
    $averages = [];
    foreach (all('SELECT g.student_id, COUNT(*) grade_count, AVG(g.grade) average FROM grades g
            JOIN students s ON s.id=g.student_id WHERE s.teacher_id=? GROUP BY g.student_id',[$teacherId]) as $row) {
        $averages[(int)$row['student_id']] = $row;
    }
    foreach ($rows as $index => $row) {
        $id = (int)$row['id'];
        $counted = (int)$row['recorded'] - (int)$row['excused'];
        $average = isset($averages[$id]) ? (float)$averages[$id]['average'] : null;
        $rate = $counted ? round(100*(int)$row['present']/$counted, 1) : null;
        $rows[$index] += [
            'counted'        => $counted,
            'rate'           => $rate,
            'average'        => $average,
            'grade_count'    => (int)($averages[$id]['grade_count'] ?? 0),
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
