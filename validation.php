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
    'Partial subject is renormalised and provisional' => subjectBreakdown([['subject'=>'A','period'=>'Prelim','grade'=>'95','units'=>3.0]])['A']
        === ['periods'=>['Prelim'=>95.0],'units'=>3.0,'title'=>'A','weighted'=>95.0,'complete'=>false,'remark'=>'Provisional'],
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

    // --- school year and semester -------------------------------------------
    'School year must be two consecutive years' => validSchoolYear('2026-2027')
        && !validSchoolYear('2026-2028') && !validSchoolYear('2026') && !validSchoolYear('2026-2025'),
    'Term label reads year and semester' => termLabel(['school_year'=>'2026-2027','semester'=>'1st']) === '2026-2027  1st sem'
        && termLabel(null) === 'All terms',
    'Term 0 adds no SQL; any other term binds one parameter' => (function(){
        $none = []; $all = termClause(0,$none);
        $some = []; $one = termClause(7,$some,'a');
        return $all === '' && $none === [] && $one === ' AND a.term_id = ?' && $some === [7];
    })(),
    // --- subjects and the unit-weighted GWA ---------------------------------
    'Subject code accepts a real code and rejects junk' => validSubjectCode('ITEC 116')
        && validSubjectCode('GE-1.2') && !validSubjectCode('A') && !validSubjectCode('<script>')
        && !validSubjectCode(str_repeat('x',21)),
    'Units must be above 0 and at most 12' => validUnits('3') && validUnits('1.5') && validUnits('12')
        && !validUnits('0') && !validUnits('12.5') && !validUnits('3.25') && !validUnits('-3'),
    'GWA weights each subject by its units' => weightedOverall([
            'A'=>['weighted'=>90.0,'units'=>5.0],
            'B'=>['weighted'=>80.0,'units'=>1.0],
        ]) === 88.33,
    'GWA ignores a subject with no mark' => weightedOverall([
            'A'=>['weighted'=>90.0,'units'=>3.0],
            'B'=>['weighted'=>null,'units'=>3.0],
        ]) === 90.0,
    'Total units count only subjects that have a mark' => totalUnits([
            'A'=>['weighted'=>90.0,'units'=>3.0],
            'B'=>['weighted'=>null,'units'=>5.0],
        ]) === 3.0,
    'Units carry through the subject breakdown' => subjectBreakdown([
            ['subject'=>'ITEC 116','subject_title'=>'Systems Integration','units'=>'5.0','period'=>'Prelim','grade'=>'90'],
        ])['ITEC 116']['units'] === 5.0,
    // --- second factor -------------------------------------------------------
    'Base32 round-trips' => base32Decode(base32Encode('12345678901234567890')) === '12345678901234567890',
    'A generated secret passes the secret validator' => validTotpSecret(base32Encode(str_repeat('k',20)))
        && !validTotpSecret('not base32!') && !validTotpSecret('ABC'),
    // RFC 6238 test vector: the ASCII secret "12345678901234567890" at T=59.
    'TOTP matches the RFC 6238 vector' => (function(){
        $secret = base32Encode('12345678901234567890');
        return totpCode($secret, intdiv(59,30)) === substr('94287082', -TOTP_DIGITS);
    })(),
    'TOTP accepts one step of clock drift either way, and no more' => (function(){
        $secret = newTotpSecret(); $now = intdiv(time(), TOTP_PERIOD);
        return totpVerify($secret, totpCode($secret))
            && totpVerify($secret, totpCode($secret, $now - 1))
            && totpVerify($secret, totpCode($secret, $now + 1))
            && !totpVerify($secret, totpCode($secret, $now + 5))
            && !totpVerify($secret, '000000 extra');
    })(),
    'Every new secret differs and decodes to 20 bytes' => (function(){
        $a = newTotpSecret(); $b = newTotpSecret();
        return $a !== $b && validTotpSecret($a) && strlen(base32Decode($a)) === 20;
    })(),
    'The otpauth link names the issuer and the account' => str_starts_with(
            totpUri('ms_cruz','ABCDEFGHIJKLMNOP'), 'otpauth://totp/ClassTrack%3Ams_cruz?secret=ABCDEFGHIJKLMNOP')
        && str_contains(totpUri('ms_cruz','ABCDEFGHIJKLMNOP'), 'issuer=ClassTrack'),
    // --- recovery codes ------------------------------------------------------
    'A recovery code is hashed like an invite code, never stored in the clear' =>
        resetHash('0123-4567-89ab-cdef-0123-4567-89ab-cdef') === hash('sha256','0123456789abcdef0123456789abcdef')
        && validResetCode('0123456789ABCDEF0123456789abcdef') && !validResetCode('short'),
    // --- bulk import ---------------------------------------------------------
    'CSV import reads the header and keeps the line number' => (function(){
        $rows = parseCsv("student_number,display_name,section\r\n2026-010,Jose Rizal,BSIT 3-1\r\n", ['student_number']);
        return count($rows) === 1 && $rows[0]['display_name'] === 'Jose Rizal' && $rows[0]['_line'] === 2;
    })(),
    'CSV import strips a byte-order mark and skips blank lines' => (function(){
        $rows = parseCsv("\xEF\xBB\xBFstudent_number,date,status\n\n2026-010,2026-01-05,Present\n\n", ['student_number','date','status']);
        return count($rows) === 1 && $rows[0]['student_number'] === '2026-010' && $rows[0]['status'] === 'Present';
    })(),
    'CSV import refuses a missing column, a lone header and a too-wide row' => (function(){
        $missing = false; $headerOnly = false; $wide = false;
        try { parseCsv("a,b\n1,2\n", ['student_number']); } catch (DomainException) { $missing = true; }
        try { parseCsv("student_number\n", ['student_number']); } catch (DomainException) { $headerOnly = true; }
        try { parseCsv("student_number\n1,2,3\n", ['student_number']); } catch (DomainException) { $wide = true; }
        return $missing && $headerOnly && $wide;
    })(),
    'CSV import refuses a file past the row and size caps' => (function(){
        $tooMany = false; $tooBig = false;
        try { parseCsv("student_number\n".str_repeat("2026-001\n", IMPORT_MAX_ROWS + 1), ['student_number']); }
        catch (DomainException) { $tooMany = true; }
        try { parseCsv("student_number\n".str_repeat('x', IMPORT_MAX_BYTES + 1), ['student_number']); }
        catch (DomainException) { $tooBig = true; }
        return $tooMany && $tooBig;
    })(),
];
foreach ($checks as $name=>$pass) echo ($pass?'PASS':'FAIL')." - $name\n";
exit(in_array(false,$checks,true)?1:0);
