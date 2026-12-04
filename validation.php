<?php
// Run with: php tests/validation.php (CLI only, no database required).
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require __DIR__.'/bootstrap.php';
$checks = [
    'Valid student number' => validStudentNumber('2026-001'),
    'Reject invalid student number' => !validStudentNumber('x<script>'),
    'Accept 0 and 100 grade' => validGrade('0') && validGrade('100'),
    'Accept decimal grade' => validGrade('91.50'),
    'Reject out of range grades' => !validGrade('101') && !validGrade('-1'),
    'Reject malformed grade' => !validGrade('1e2') && !validGrade('12.345'),
    'Accept today' => validDate(date('Y-m-d')),
    'Reject future/invalid date' => !validDate(date('Y-m-d',strtotime('+1 day'))) && !validDate('2025-02-30'),
    'Reject short password' => !validPassword('short'),
    'Accept long password' => validPassword('A-Unique-Pass!2026'),
    'Reject excessive/null password' => !validPassword(str_repeat('x',73)) && !validPassword("longpassword\0"),
    'Escape HTML output' => e('<script>"') === '&lt;script&gt;&quot;',
    'Weighted subject grade' => subjectBreakdown([
            ['subject'=>'ITEC 116','period'=>'Prelim','grade'=>'90'],
            ['subject'=>'ITEC 116','period'=>'Midterm','grade'=>'80'],
            ['subject'=>'ITEC 116','period'=>'Final','grade'=>'70'],
        ])['ITEC 116']['weighted'] === 79.0,
    'Complete subject passes at the threshold' => subjectBreakdown([
            ['subject'=>'A','period'=>'Prelim','grade'=>'75'],
            ['subject'=>'A','period'=>'Midterm','grade'=>'75'],
            ['subject'=>'A','period'=>'Final','grade'=>'75'],
        ])['A']['remark'] === 'Passed',
    'Failing weighted grade' => subjectBreakdown([
            ['subject'=>'A','period'=>'Prelim','grade'=>'70'],
            ['subject'=>'A','period'=>'Midterm','grade'=>'70'],
            ['subject'=>'A','period'=>'Final','grade'=>'74'],
        ])['A']['remark'] === 'Failed',
    'Partial subject is renormalised and provisional' => subjectBreakdown([['subject'=>'A','period'=>'Prelim','grade'=>'95']])['A']
        === ['periods'=>['Prelim'=>95.0],'weighted'=>95.0,'complete'=>false,'remark'=>'Provisional'],
    'Overall weighted average skips subjects without grades' => weightedOverall([
            'A'=>['weighted'=>90.0],'B'=>['weighted'=>80.0],'C'=>['weighted'=>null],
        ]) === 85.0,
    'Grade weights total 100' => array_sum(GRADE_WEIGHTS) === 100,
    'Four attendance statuses, late counts as present' => ATTENDANCE_STATUSES === ['Present','Late','Absent','Excused']
        && PRESENT_STATUSES === ['Present','Late'],
    'CSV quotes spreadsheet formula cells' => csvCell('=cmd|calc') === '"\'=cmd|calc"' && csvCell('+1') === '"\'+1"'
        && csvCell('@SUM') === '"\'@SUM"' && csvCell('-2') === '"\'-2"',
    'CSV doubles embedded quotes' => csvCell('He said "hi"') === '"He said ""hi"""',
    'CSV leaves ordinary text alone' => csvCell('BSIT 3-1') === '"BSIT 3-1"',
    'CSV strips control characters' => csvCell("name\x07drop") === '"namedrop"',
    'CSV rows end with CRLF' => csvRow(['a','b']) === "\"a\",\"b\"\r\n",
    'Invite code accepts 32 hex characters' => validInviteCode('0123456789abcdef0123456789abcdef'),
    'Invite code ignores dashes and spaces, and case' => validInviteCode('0123-4567 89AB-CDEF 0123-4567 89ab-cdef')
        && normalizeInviteCode('0123-4567 89AB') === '0123456789ab',
    'Invite code rejects wrong length or characters' => !validInviteCode('0123456789abcdef')
        && !validInviteCode('0123456789abcdef0123456789abcdeg') && !validInviteCode(''),
    'Invite hash is a sha256 of the normalised code' => inviteHash('0123-4567-89ab-cdef-0123-4567-89ab-cdef')
        === hash('sha256','0123456789abcdef0123456789abcdef'),
    'Administrators land on the invites module' => homePage(['role'=>'admin']) === 'invites'
        && homePage(['role'=>'teacher']) === 'dashboard' && homePage(['role'=>'student']) === 'dashboard',
    'Student label survives for the change history' => studentLabel(['display_name'=>'Alex Reyes','student_number'=>'2026-001']) === 'Alex Reyes (2026-001)',
    'Admin seed hash' => password_verify('AdminDemo!2026','$2y$12$UeaSS0C01D3NezUCGPJzpeKqlRkHBoQbVKCMxdOtxUldyjMn5uv3K'),
    'Teacher seed hash' => password_verify('TeacherDemo!2026','$2y$12$xnjLbn5srAfi3JLADg9aWuRIwik7POhrwR.wdDI.eyj2AI6HdP1Q2'),
    'Student seed hash' => password_verify('StudentDemo!2026','$2y$12$642QnmzgtdpLnnpiq4d0fun5Wl/WeEEpJ5lFgJCPFxxjmsfqgEmju'),
];
foreach ($checks as $name=>$pass) echo ($pass?'PASS':'FAIL')." - $name\n";
exit(in_array(false,$checks,true)?1:0);
