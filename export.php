<?php
declare(strict_types=1);
// CSV export. Read-only, so GET is allowed, but the same role and ownership
// rules as the pages apply: a teacher exports only their own students, and a
// student exports only their own records.
require __DIR__.'/bootstrap.php';

$user = currentUser();
if (!$user) abortRequest(401, 'Sign in to download records.');
if ($user['must_change']) abortRequest(403, 'Change your temporary password first.');

// Downloads are a teacher tool. Students may read their records in the app but
// not export them, and the administrator has no access to student records.
if ($user['role'] !== 'teacher') abortRequest(403, 'Only teachers can download records.');
$type = param('type');
if (!in_array($type, ['attendance','grades','progress'], true)) abortRequest(400, 'Choose attendance, grades or progress.');

// Downloads follow the term chosen in the app, so a file matches the screen
// it was requested from.
$termId = currentTermId();
$termName = termLabel(findTerm($termId));
$from = param('from'); $to = param('to');
if ($from !== '' && !validDate($from)) abortRequest(400, 'The start date is not valid.');
if ($to !== '' && !validDate($to)) abortRequest(400, 'The end date is not valid.');
if ($from !== '' && $to !== '' && $from > $to) abortRequest(400, 'The start date is after the end date.');

// Resolve the students this download may include: only this teacher's own.
$students = studentList((int)$user['id']);
if (param('student') !== '') {
    $students = [ownedStudent(intId(param('student')), (int)$user['id'])];
} elseif (param('section') !== '') {
    // PHP has already decoded the query string; decoding twice would corrupt
    // a section name containing + or %.
    $section = param('section');
    $students = array_values(array_filter($students, fn($row)=>$row['section'] === $section));
}

$rows = [];
if ($type === 'attendance') {
    $rows[] = ['Student ID','Name','Section','Term','Date','Subject','Status'];
    foreach ($students as $student) {
        foreach (attendanceRows((int)$student['id'], $from, $to, $termId) as $record) {
            $rows[] = [$student['student_number'],$student['display_name'],$student['section'],$termName,
                $record['attendance_date'],$record['subject'] ?? 'Whole day',$record['status']];
        }
    }
} elseif ($type === 'grades') {
    $rows[] = array_merge(['Student ID','Name','Section','Term','Subject','Title','Units'], GRADE_PERIODS, ['Weighted','Remark']);
    foreach ($students as $student) {
        $stats = summary((int)$student['id'], $termId);
        foreach ($stats['subjects'] as $name => $subject) {
            $periods = array_map(fn($period)=>isset($subject['periods'][$period]) ? number_format($subject['periods'][$period],2) : '', GRADE_PERIODS);
            $rows[] = array_merge(
                [$student['student_number'],$student['display_name'],$student['section'],$termName,
                 $name,$subject['title'],number_format((float)$subject['units'],1)],
                $periods,
                [$subject['weighted'] === null ? '' : number_format($subject['weighted'],2), $subject['remark']]
            );
        }
    }
} else {
    $rows[] = ['Student ID','Name','Section','Term','Recorded days','Counted days','Present','Attendance rate','Grade records','Units','GWA','Flags'];
    foreach (classProgress((int)$user['id'], $termId) as $record) {
        $flags = array_filter(['Low attendance'=>$record['low_attendance'],'Low grades'=>$record['low_grades']]);
        $rows[] = [
            $record['student_number'],$record['display_name'],$record['section'],$termName,
            $record['recorded'],$record['counted'],$record['present'],
            $record['rate'] === null ? '' : $record['rate'],
            $record['grade_count'],
            number_format((float)$record['units'],1),
            $record['average'] === null ? '' : number_format($record['average'],2),
            implode(' + ', array_keys($flags)),
        ];
    }
}

// Replace the HTML headers bootstrap.php sent, then stream the file.
$filename = 'classtrack-'.$type.'-'.date('Y-m-d').'.csv';
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="'.$filename.'"');
header('Content-Security-Policy: default-src \'none\'');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, private');
echo "\xEF\xBB\xBF"; // BOM, so Excel reads UTF-8 names correctly
foreach ($rows as $row) echo csvRow($row);
