<?php
// Saves one attendance record and logs the change. The caller owns the transaction
// and must already have verified that the teacher owns the student.
// $subjectId is null for a whole-day record.
function saveAttendanceRecord(int $teacherId, array $student, string $date, string $status, int $termId, ?int $subjectId = null, ?string $subjectCode = null): void {
    $studentId = (int)$student['id'];
    $key = $subjectCode === null ? $date : "$date - $subjectCode";
    $before = one('SELECT status FROM attendance WHERE student_id=? AND attendance_date=? AND COALESCE(subject_id,0)=?',
        [$studentId,$date,$subjectId ?? 0]);
    query('INSERT INTO attendance (student_id,term_id,attendance_date,subject_id,status) VALUES (?,?,?,?,?)
        ON DUPLICATE KEY UPDATE status=VALUES(status), term_id=VALUES(term_id)',
        [$studentId,$termId,$date,$subjectId,$status]);
    audit($teacherId,$studentId,'attendance',$key,$before['status'] ?? null,$status,studentLabel($student));
}

// The subject chosen on an attendance form: '' means the whole day.
function attendanceSubject(string $raw): ?array {
    if ($raw === '' || $raw === '0') return null;
    $subject = findSubject(intId($raw));
    if (!$subject) throw new DomainException('Choose a subject from the list, or record the whole day.');
    return $subject;
}

// Completes a sign-in once the password, and any second factor, have passed.
function startSession(array $account): never {
    clearSession();
    $_SESSION['userId'] = (int)$account['id'];
    $_SESSION['authVersion'] = (int)$account['auth_version'];
    $_SESSION['lastActivity'] = time();
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
    flash('Signed in successfully.');
    redirect($account['must_change'] ? 'account' : homePage($account));
}

// All changes require POST, a valid CSRF token and the appropriate role.
function handlePost(?array $user): never {
    if (!hash_equals($_SESSION['csrf'], post('csrf'))) abortRequest(403,'Invalid or expired form token. Reload the page and try again.');
    $action = post('action');
    if ($action === 'login') {
        if ($user) redirect(homePage($user));
        $username = strtolower(trim(post('username')));
        $password = post('password');
        if (!validStudentNumber($username) || strlen($password)>72 || str_contains($password,"\0")) {
            flash('Invalid username or password.','error'); redirect('login');
        }
        // Fixed-window, persistent throttling by username and source IP.
        $keys = [hash('sha256','account:'.$username),hash('sha256','ip:'.($_SERVER['REMOTE_ADDR'] ?? 'unknown'))];
        // Reserve an attempt per key before password verification, then judge them.
        $attempts = array_map('reserveAttempt', $keys);
        foreach ($attempts as $index => $count) {
            if ($count > ($index === 0 ? 8 : 40)) { flash('Too many sign-in attempts. Try again in 15 minutes.','error'); redirect('login'); }
        }
        $account = one('SELECT * FROM users WHERE username=?',[$username]);
        // Dummy hash prevents an obvious timing difference for unknown usernames.
        $verified = password_verify($password,$account['password_hash'] ?? '$2y$12$bx0NfY3MPTqtjglRilfPfeX6rvmec/mZxgCzIc4knLjo6iyPSgVea');
        if (!$account || !$verified) { flash('Invalid username or password.','error'); redirect('login'); }
        query('DELETE FROM login_limits WHERE limit_key=?',[$keys[0]]);
        // Opportunistic cleanup so the throttle table does not grow without bound.
        if (random_int(1,50) === 1) query('DELETE FROM login_limits WHERE window_start < NOW()-INTERVAL 1 DAY');
        // IP counter is kept so repeated attempts across accounts remain limited.
        if (password_needs_rehash($account['password_hash'],PASSWORD_DEFAULT)) query('UPDATE users SET password_hash=? WHERE id=? AND password_hash=?',[password_hash($password,PASSWORD_DEFAULT),$account['id'],$account['password_hash']]);
        // The password was right. If this account carries a second factor the
        // session is not created yet: only a short-lived pending marker is.
        if ((int)$account['totp_enabled'] === 1 && validTotpSecret((string)$account['totp_secret'])) {
            clearSession();
            $_SESSION['pending2fa'] = ['id'=>(int)$account['id'],'at'=>time()];
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            redirect('twofactor');
        }
        startSession($account);
    }
    if ($action === 'verifyTotp') {
        // Second step of sign-in. The marker expires on its own, so an abandoned
        // half-sign-in cannot be completed later.
        $pending = $_SESSION['pending2fa'] ?? null;
        if (!is_array($pending) || time() - (int)$pending['at'] > 300) {
            unset($_SESSION['pending2fa']);
            flash('That sign-in took too long. Start again.','error'); redirect('login');
        }
        $account = one('SELECT * FROM users WHERE id=?',[(int)$pending['id']]);
        if (!$account) { unset($_SESSION['pending2fa']); flash('Invalid username or password.','error'); redirect('login'); }
        if (reserveAttempt(hash('sha256','totp:'.$account['id'])) > 8) {
            unset($_SESSION['pending2fa']);
            flash('Too many codes tried. Try again in 15 minutes.','error'); redirect('login');
        }
        if (!totpVerify((string)$account['totp_secret'], post('code'))) {
            flash('That code is not right. Check your authenticator app and try again.','error'); redirect('twofactor');
        }
        query('DELETE FROM login_limits WHERE limit_key=?',[hash('sha256','totp:'.$account['id'])]);
        unset($_SESSION['pending2fa']);
        startSession($account);
    }
    if ($action === 'redeemReset') {
        // Offline recovery: the administrator hands over a one-time code, and
        // the owner of the account spends it here to set a new password.
        if ($user) redirect(homePage($user));
        try {
            if (reserveAttempt(hash('sha256','reset:'.($_SERVER['REMOTE_ADDR'] ?? 'unknown'))) > RESET_ATTEMPT_LIMIT) {
                throw new DomainException('Too many attempts from this network. Try again in 15 minutes.');
            }
            $username = strtolower(trim(post('username')));
            $code = post('reset_code');
            $new = post('new_password');
            if (!validStudentNumber($username) || !validResetCode($code)) {
                throw new DomainException('Check the username and the 32-character recovery code.');
            }
            if (!validPassword($new) || $new !== post('confirm_password')) {
                throw new DomainException('Choose a password of 12–72 bytes and confirm it correctly.');
            }
            db()->beginTransaction();
            // Lock the row so one code cannot be spent twice at the same moment.
            $reset = one('SELECT p.id,p.user_id FROM password_resets p JOIN users u ON u.id=p.user_id
                WHERE p.code_hash=? AND p.used_at IS NULL AND p.expires_at > NOW() AND u.username=? FOR UPDATE',
                [resetHash($code),$username]);
            // One message for every failure, so nothing is learned from trying.
            if (!$reset) throw new DomainException('That recovery code is not valid, has already been used, or has expired.');
            // A recovered account loses its second factor as well: whoever lost
            // the password has usually lost the authenticator too, and the
            // administrator has already vouched for them by issuing the code.
            query('UPDATE users SET password_hash=?,must_change=0,auth_version=auth_version+1,totp_secret=NULL,totp_enabled=0 WHERE id=?',
                [password_hash($new,PASSWORD_DEFAULT),(int)$reset['user_id']]);
            query('UPDATE password_resets SET used_at=NOW() WHERE id=? AND used_at IS NULL',[(int)$reset['id']]);
            audit((int)$reset['user_id'],null,'password','recovery code',null,'password reset by code');
            db()->commit();
            query('DELETE FROM login_limits WHERE limit_key=?',[hash('sha256','reset:'.($_SERVER['REMOTE_ADDR'] ?? 'unknown'))]);
            flash('Password updated. Sign in with your new password.');
            redirect('login');
        } catch (DomainException $ex) {
            if (db()->inTransaction()) db()->rollBack();
            flash($ex->getMessage(),'error'); redirect('recover');
        }
    }
    if ($action === 'register') {
        // Creating a teacher account from a one-time invite code. There is no
        // public sign-up: without an unused, unexpired code this does nothing.
        if ($user) redirect(homePage($user));
        $config = require __DIR__.'/config.php';
        if (!empty($config['invite_local_only']) && !requestIsLocal()) {
            abortRequest(403,'Teacher accounts can only be created from the server itself.');
        }
        try {
            // Throttled by source IP so a code cannot be guessed by repetition.
            if (reserveAttempt(hash('sha256','register:'.($_SERVER['REMOTE_ADDR'] ?? 'unknown'))) > REGISTER_ATTEMPT_LIMIT) {
                throw new DomainException('Too many attempts from this network. Try again in 15 minutes.');
            }
            $code = post('invite_code');
            $username = strtolower(trim(post('username')));
            $name = textField('display_name',120,'full name');
            $password = post('new_password');
            if (!validInviteCode($code)) throw new DomainException('Enter the 32-character invite code exactly as it was given to you.');
            if (!validStudentNumber($username)) throw new DomainException('Username must have 3–32 letters, numbers, hyphens or underscores.');
            if (!validPassword($password) || $password !== post('confirm_password')) throw new DomainException('Choose a password of 12–72 bytes and confirm it correctly.');
            db()->beginTransaction();
            // Lock the invite row so two people cannot redeem the same code.
            $invite = one('SELECT id FROM teacher_invites WHERE code_hash=? AND used_by IS NULL AND expires_at > NOW() FOR UPDATE',[inviteHash($code)]);
            if (!$invite) throw new DomainException('That invite code is not valid, has already been used, or has expired.');
            if (one('SELECT id FROM users WHERE username=?',[$username])) throw new DomainException('That username is already taken.');
            // The account is a teacher because this route only makes teachers:
            // no role is read from the form. The password is the teacher's own,
            // so no forced change is required.
            query("INSERT INTO users (username,password_hash,role,display_name,must_change) VALUES (?,?,'teacher',?,0)",[$username,password_hash($password,PASSWORD_DEFAULT),$name]);
            $newId = (int)db()->lastInsertId();
            query('UPDATE teacher_invites SET used_by=?,used_at=NOW() WHERE id=? AND used_by IS NULL',[$newId,$invite['id']]);
            db()->commit();
            query('DELETE FROM login_limits WHERE limit_key=?',[hash('sha256','register:'.($_SERVER['REMOTE_ADDR'] ?? 'unknown'))]);
            flash('Teacher account created. Sign in with your new username and password.');
            redirect('login');
        } catch (DomainException $ex) {
            if (db()->inTransaction()) db()->rollBack();
            flash($ex->getMessage(),'error'); redirect('register');
        } catch (PDOException $ex) {
            if (db()->inTransaction()) db()->rollBack();
            if (($ex->errorInfo[1] ?? 0) === 1062) { flash('That username is already taken.','error'); redirect('register'); }
            throw $ex;
        }
    }
    if (!$user) abortRequest(401,'Please sign in first.');
    if ($action === 'logout') {
        clearSession(); $_SESSION['csrf']=bin2hex(random_bytes(32)); flash('You have been signed out.'); redirect('login');
    }
    if ($action === 'changePassword') {
        try {
            $old=post('current_password'); $new=post('new_password');
            $row=one('SELECT password_hash FROM users WHERE id=?',[$user['id']]);
            if (strlen($old)>72 || str_contains($old,"\0") || !password_verify($old,$row['password_hash'])) throw new DomainException('Your current password is incorrect.');
            if (!validPassword($new) || $new!==post('confirm_password') || $new===$old) throw new DomainException('Choose a different password, 12–72 bytes, and confirm it correctly.');
            query('UPDATE users SET password_hash=?,must_change=0,auth_version=auth_version+1 WHERE id=?',[password_hash($new,PASSWORD_DEFAULT),$user['id']]);
            session_regenerate_id(true); $_SESSION['authVersion']=(int)$user['auth_version']+1; $_SESSION['csrf']=bin2hex(random_bytes(32)); flash('Password updated. Other sessions have been invalidated.'); redirect(homePage($user));
        } catch (DomainException $ex) { flash($ex->getMessage(),'error'); redirect('account'); }
    }
    if ($user['must_change']) abortRequest(403,'Change your temporary password first.');

    // ---------------------------------------------- the user's own second factor
    if (in_array($action,['startTotp','confirmTotp','disableTotp'],true)) {
        try {
            if ($action === 'startTotp') {
                // The secret lives in the session until a correct code proves the
                // app holds it too, so a half-finished setup cannot lock anyone out.
                $_SESSION['totpSetup'] = newTotpSecret();
                redirect('account');
            }
            if ($action === 'confirmTotp') {
                $secret = (string)($_SESSION['totpSetup'] ?? '');
                if (!validTotpSecret($secret)) throw new DomainException('Start the setup again: that one timed out.');
                if (!totpVerify($secret, post('code'))) throw new DomainException('That code is not right. Check the app clock and try again.');
                query('UPDATE users SET totp_secret=?,totp_enabled=1 WHERE id=?',[$secret,$user['id']]);
                audit((int)$user['id'],null,'password','two-factor','off','on');
                unset($_SESSION['totpSetup']);
                flash('Two-factor sign-in is on. You will be asked for a code at every sign-in.');
                redirect('account');
            }
            // Turning it off asks for the current password, so a borrowed session
            // cannot quietly remove the second factor.
            $row = one('SELECT password_hash FROM users WHERE id=?',[$user['id']]);
            if (!password_verify(post('current_password'), $row['password_hash'])) throw new DomainException('Your current password is incorrect.');
            query('UPDATE users SET totp_secret=NULL,totp_enabled=0 WHERE id=?',[$user['id']]);
            audit((int)$user['id'],null,'password','two-factor','on','off');
            flash('Two-factor sign-in is off.');
            redirect('account');
        } catch (DomainException $ex) { flash($ex->getMessage(),'error'); redirect('account'); }
    }

    // The working school year and semester, kept in the session. Available to
    // every signed-in role, because it only changes what they are shown.
    if ($action === 'setTerm') {
        $id = post('term_id') === '0' ? 0 : (int)post('term_id');
        if ($id !== 0 && !findTerm($id)) { flash('That term is not available.','error'); redirect(homePage($user)); }
        $_SESSION['termId'] = $id;
        $back = post('return_page');
        redirect($back !== '' && preg_match('/\A[a-z]{4,20}\z/', $back) === 1 ? $back : homePage($user));
    }

    // ------------------------------------------------- administrator modules
    if (in_array($action,['createInvite','revokeInvite'],true)) {
        requireRole($user,'admin');
        $adminId = (int)$user['id'];
        try {
            if ($action === 'createInvite') {
                if (openInviteCount($adminId) >= INVITE_MAX_OPEN) throw new DomainException('You already have '.INVITE_MAX_OPEN.' unused invite codes. Revoke one first.');
                // The code is shown to the administrator once; only its hash is stored.
                $code = bin2hex(random_bytes(16));
                query('INSERT INTO teacher_invites (code_hash,created_by,expires_at) VALUES (?,?,NOW()+INTERVAL ? DAY)',[inviteHash($code),$adminId,INVITE_TTL_DAYS]);
                $_SESSION['newInvite'] = $code;
                flash('Invite code created. Copy it now: it is shown only once.');
                redirect('invites');
            }
            $invite = one('SELECT id FROM teacher_invites WHERE id=? AND created_by=? AND used_by IS NULL',[intId(post('invite_id')),$adminId]);
            if (!$invite) throw new DomainException('That invite code is not available to revoke.');
            query('DELETE FROM teacher_invites WHERE id=? AND created_by=? AND used_by IS NULL',[$invite['id'],$adminId]);
            flash('Invite code revoked. It can no longer be used.');
            redirect('invites');
        } catch (DomainException $ex) { flash($ex->getMessage(),'error'); redirect('invites'); }
    }

    if (in_array($action,['createReset','revokeReset'],true)) {
        requireRole($user,'admin');
        try {
            if ($action === 'createReset') {
                $target = one("SELECT id,username,display_name FROM users WHERE id=? AND role IN ('teacher','admin')",[intId(post('user_id'))]);
                if (!$target) throw new DomainException('Choose a teacher or administrator account.');
                if (openResetCount((int)$target['id']) > 0) throw new DomainException('That account already has an unused recovery code. Revoke it first.');
                $code = bin2hex(random_bytes(16));
                query('INSERT INTO password_resets (code_hash,user_id,created_by,expires_at) VALUES (?,?,?,NOW()+INTERVAL ? HOUR)',
                    [resetHash($code),(int)$target['id'],(int)$user['id'],RESET_TTL_HOURS]);
                audit((int)$user['id'],null,'password','recovery code issued',null,$target['username']);
                $_SESSION['newReset'] = ['code'=>$code,'username'=>$target['username'],'name'=>$target['display_name']];
                flash('Recovery code created. Copy it now: it is shown only once.');
                redirect('recovery');
            }
            $reset = one('SELECT id FROM password_resets WHERE id=? AND used_at IS NULL',[intId(post('reset_id'))]);
            if (!$reset) throw new DomainException('That recovery code is not available to revoke.');
            query('DELETE FROM password_resets WHERE id=? AND used_at IS NULL',[(int)$reset['id']]);
            flash('Recovery code revoked. It can no longer be used.');
            redirect('recovery');
        } catch (DomainException $ex) { flash($ex->getMessage(),'error'); redirect('recovery'); }
    }

    if (in_array($action,['saveTerm','activateTerm'],true)) {
        requireRole($user,'admin');
        try {
            if ($action === 'activateTerm') {
                $term = findTerm(intId(post('term_id')));
                if (!$term) throw new DomainException('That term is not available.');
                db()->beginTransaction();
                query('UPDATE terms SET is_active=0 WHERE is_active=1');
                query('UPDATE terms SET is_active=1 WHERE id=?',[(int)$term['id']]);
                db()->commit();
                $_SESSION['termId'] = (int)$term['id'];
                flash('Active term set to '.termLabel($term).'.');
                redirect('terms');
            }
            $year = trim(post('school_year')); $semester = post('semester');
            if (!validSchoolYear($year)) throw new DomainException('Enter the school year as two consecutive years, for example 2026-2027.');
            if (!in_array($semester,SEMESTERS,true)) throw new DomainException('Choose a semester.');
            if (one('SELECT id FROM terms WHERE school_year=? AND semester=?',[$year,$semester])) {
                throw new DomainException('That school year and semester already exists.');
            }
            query('INSERT INTO terms (school_year,semester,is_active) VALUES (?,?,?)',
                [$year,$semester,activeTerm() ? 0 : 1]);
            flash('Term added.');
            redirect('terms');
        } catch (DomainException $ex) { if (db()->inTransaction()) db()->rollBack(); flash($ex->getMessage(),'error'); redirect('terms'); }
    }

    requireRole($user,'teacher');
    $teacherId=(int)$user['id'];
    $fallback = match($action) {
        'saveStudent','resetPassword','deleteStudent','addTeacher','removeTeacher'=>'students',
        'saveAttendance','deleteAttendance'=>'attendance',
        'saveSheet'=>'sheet',
        'saveGrade','deleteGrade'=>'grades',
        'saveSubject','deleteSubject'=>'subjects',
        'importStudents','importAttendance','importGrades'=>'import',
        default=>'dashboard',
    };
    try {
        switch ($action) {
            case 'saveStudent':
                $studentNumber=textField('student_number',32,'student ID');
                if (!validStudentNumber($studentNumber)) throw new DomainException('Student ID must have 3–32 letters, numbers, hyphens or underscores.');
                $name=textField('display_name',120,'student name'); $section=textField('section',60,'class / section');
                $id=post('student_id') === '' ? null : intId(post('student_id'));
                $existing=$id ? ownedStudent($id,$teacherId) : null;
                if (!$id && !validPassword(post('password'))) throw new DomainException('Temporary password must contain 12–72 bytes.');
                db()->beginTransaction();
                if ($existing) {
                    query('UPDATE users SET display_name=?,username=? WHERE id=?',[$name,strtolower($studentNumber),$existing['user_id']]);
                    query('UPDATE students SET student_number=?,section=? WHERE id=?',[$studentNumber,$section,$id]);
                    audit($teacherId,$id,'profile','details',$existing['display_name'].' / '.$existing['student_number'].' / '.$existing['section'],"$name / $studentNumber / $section","$name ($studentNumber)");
                } else {
                    query("INSERT INTO users (username,password_hash,role,display_name,must_change) VALUES (?,?,'student',?,1)",[strtolower($studentNumber),password_hash(post('password'),PASSWORD_DEFAULT),$name]);
                    $userId=(int)db()->lastInsertId();
                    query('INSERT INTO students (user_id,teacher_id,student_number,section) VALUES (?,?,?,?)',[$userId,$teacherId,$studentNumber,$section]);
                    $newId=(int)db()->lastInsertId();
                    // The creating teacher becomes the adviser, and the first
                    // member of the student's teaching team.
                    query('INSERT INTO student_teachers (student_id,teacher_id,is_adviser) VALUES (?,?,1)',[$newId,$teacherId]);
                    audit($teacherId,$newId,'profile','created',null,"$name / $studentNumber / $section","$name ($studentNumber)");
                }
                db()->commit(); flash($id?'Student information updated.':'Student account created. Share the temporary password privately.'); redirect('students');
            case 'addTeacher':
                // Co-teachers: another teacher gains the same access to this
                // student. Only the adviser may change the team.
                $student=advisedStudent(intId(post('student_id')),$teacherId);
                $colleague=one("SELECT id,display_name FROM users WHERE id=? AND role='teacher'",[intId(post('teacher_id'))]);
                if (!$colleague) throw new DomainException('Choose a teacher account.');
                if (teachesStudent((int)$student['id'],(int)$colleague['id'])) throw new DomainException('That teacher already holds this student.');
                db()->beginTransaction();
                query('INSERT IGNORE INTO student_teachers (student_id,teacher_id,is_adviser) VALUES (?,?,0)',[(int)$student['id'],(int)$colleague['id']]);
                audit($teacherId,(int)$student['id'],'teacher','co-teacher added',null,$colleague['display_name'],studentLabel($student));
                db()->commit();
                flash($colleague['display_name'].' can now see and edit this student.');
                redirect('students',['edit'=>$student['id']]);
            case 'removeTeacher':
                $student=advisedStudent(intId(post('student_id')),$teacherId);
                $colleagueId=intId(post('teacher_id'));
                if ($colleagueId === (int)$student['teacher_id']) throw new DomainException('The adviser cannot be removed. Make another teacher the adviser first.');
                $colleague=one('SELECT u.display_name FROM student_teachers st JOIN users u ON u.id=st.teacher_id WHERE st.student_id=? AND st.teacher_id=?',[(int)$student['id'],$colleagueId]);
                if (!$colleague) throw new DomainException('That teacher does not hold this student.');
                db()->beginTransaction();
                query('DELETE FROM student_teachers WHERE student_id=? AND teacher_id=? AND is_adviser=0',[(int)$student['id'],$colleagueId]);
                audit($teacherId,(int)$student['id'],'teacher','co-teacher removed',$colleague['display_name'],null,studentLabel($student));
                db()->commit();
                flash($colleague['display_name'].' no longer has access to this student.');
                redirect('students',['edit'=>$student['id']]);
            case 'resetPassword':
                $student=ownedStudent(intId(post('student_id')),$teacherId);
                if (!validPassword(post('password'))) throw new DomainException('Temporary password must contain 12–72 bytes.');
                query('UPDATE users SET password_hash=?,must_change=1,auth_version=auth_version+1 WHERE id=?',[password_hash(post('password'),PASSWORD_DEFAULT),$student['user_id']]);
                audit($teacherId,(int)$student['id'],'password','temporary password',null,'reset by teacher',studentLabel($student));
                flash('Temporary password set. Existing student sessions were invalidated.'); redirect('students',['edit'=>$student['id']]);
            case 'saveAttendance':
                $id=intId(post('student_id')); $student=ownedStudent($id,$teacherId);
                $date=post('attendance_date'); $status=post('status');
                $subject=attendanceSubject(post('subject_id'));
                if (!validDate($date)) throw new DomainException('Select a valid date that is not in the future.');
                if (!in_array($status,ATTENDANCE_STATUSES,true)) throw new DomainException('Select one of the available attendance statuses.');
                db()->beginTransaction();
                saveAttendanceRecord($teacherId,$student,$date,$status,writeTermId(),
                    $subject ? (int)$subject['id'] : null, $subject['code'] ?? null);
                db()->commit();
                flash('Attendance saved. An existing record for this date was updated.'); redirect('attendance',['student'=>$id]);
            case 'deleteAttendance':
                $id=intId(post('student_id')); $student=ownedStudent($id,$teacherId);
                $date=post('attendance_date');
                $subject=attendanceSubject(post('subject_id'));
                $subjectId=$subject ? (int)$subject['id'] : 0;
                if (!validDate($date)) throw new DomainException('Select a valid date to remove.');
                $before=one('SELECT status FROM attendance WHERE student_id=? AND attendance_date=? AND COALESCE(subject_id,0)=?',[$id,$date,$subjectId]);
                if (!$before) throw new DomainException('There is no attendance record on that date.');
                db()->beginTransaction();
                query('DELETE FROM attendance WHERE student_id=? AND attendance_date=? AND COALESCE(subject_id,0)=?',[$id,$date,$subjectId]);
                audit($teacherId,$id,'attendance',$subject ? "$date - {$subject['code']}" : $date,$before['status'],null,studentLabel($student));
                db()->commit();
                flash('Attendance record deleted.'); redirect('attendance',['student'=>$id]);
            case 'deleteGrade':
                $id=intId(post('student_id')); $student=ownedStudent($id,$teacherId);
                $subject=findSubject(intId(post('subject_id')));
                if (!$subject) throw new DomainException('Choose a subject from the list.');
                $period=post('period');
                $termId=writeTermId();
                if (!in_array($period,GRADE_PERIODS,true)) throw new DomainException('Choose a valid grading period.');
                $before=one('SELECT grade FROM grades WHERE student_id=? AND subject_id=? AND period=? AND term_id=?',[$id,(int)$subject['id'],$period,$termId]);
                if (!$before) throw new DomainException('There is no grade for that subject and period in this term.');
                db()->beginTransaction();
                query('DELETE FROM grades WHERE student_id=? AND subject_id=? AND period=? AND term_id=?',[$id,(int)$subject['id'],$period,$termId]);
                audit($teacherId,$id,'grade',"{$subject['code']} - $period",number_format((float)$before['grade'],2),null,studentLabel($student));
                db()->commit();
                flash('Grade deleted.'); redirect('grades',['student'=>$id]);
            case 'deleteStudent':
                // Removing a student, like changing the teaching team, is the
                // adviser's call: a co-teacher cannot delete the record.
                $student=advisedStudent(intId(post('student_id')),$teacherId);
                // Typing the student ID is the confirmation, so a stray click cannot
                // remove a profile along with its attendance and grades.
                if (strtolower(trim(post('confirm_student_number'))) !== strtolower($student['student_number'])) {
                    throw new DomainException('Type the student ID exactly to confirm the deletion.');
                }
                db()->beginTransaction();
                $removed=deleteStudentRecords($teacherId,$student);
                db()->commit();
                flash("Student deleted, with {$removed['attendance']} attendance records and {$removed['grades']} grades. The change history was kept.");
                redirect('students');
            case 'saveSheet':
                // One POST records a whole section for a date instead of one student at a time.
                $date=post('attendance_date');
                $subject=attendanceSubject(post('subject_id'));
                if (!validDate($date)) throw new DomainException('Select a valid date that is not in the future.');
                $marks=$_POST['status'] ?? [];
                if (!is_array($marks) || !$marks) throw new DomainException('No attendance was submitted.');
                if (count($marks) > 300) throw new DomainException('That is more students than one sheet can hold.');
                // Ownership is resolved once for the whole sheet, not per row.
                $owned=[]; foreach (studentList($teacherId) as $row) $owned[(int)$row['id']]=$row;
                $saved=0; $skipped=0;
                $termId=writeTermId();
                db()->beginTransaction();
                foreach ($marks as $studentId => $status) {
                    $studentId=filter_var($studentId,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                    if ($studentId === false || !isset($owned[$studentId])) throw new DomainException('The sheet contained a student who is not in your class.');
                    if (!is_string($status) || $status === 'Skip') { $skipped++; continue; }
                    if (!in_array($status,ATTENDANCE_STATUSES,true)) throw new DomainException('The sheet contained an invalid attendance status.');
                    saveAttendanceRecord($teacherId,$owned[$studentId],$date,$status,$termId,
                        $subject ? (int)$subject['id'] : null, $subject['code'] ?? null);
                    $saved++;
                }
                db()->commit();
                flash("Attendance sheet saved: $saved recorded, $skipped left unmarked.");
                redirect('sheet',['section'=>post('section'),'date'=>$date,'subject'=>post('subject_id')]);
            case 'saveGrade':
                $id=intId(post('student_id')); $student=ownedStudent($id,$teacherId);
                $subject=findSubject(intId(post('subject_id')));
                if (!$subject) throw new DomainException('Choose a subject from the list.');
                $period=post('period'); $grade=post('grade');
                $termId=writeTermId();
                if (!in_array($period,GRADE_PERIODS,true)) throw new DomainException('Choose a valid grading period.');
                if (!validGrade($grade)) throw new DomainException('Grade must be between 0 and 100 (up to two decimal places).');
                $before=one('SELECT grade FROM grades WHERE student_id=? AND subject_id=? AND period=? AND term_id=?',[$id,(int)$subject['id'],$period,$termId]);
                db()->beginTransaction();
                query('INSERT INTO grades (student_id,subject_id,term_id,period,grade) VALUES (?,?,?,?,?)
                    ON DUPLICATE KEY UPDATE grade=VALUES(grade)',[$id,(int)$subject['id'],$termId,$period,$grade]);
                audit($teacherId,$id,'grade',"{$subject['code']} - $period",$before?number_format((float)$before['grade'],2):null,number_format((float)$grade,2),studentLabel($student));
                db()->commit();
                flash('Grade saved. An existing subject and period was updated.'); redirect('grades',['student'=>$id]);
            case 'saveSubject':
                // The subject list is shared by every teacher, so a subject that
                // already holds grades keeps its code and can only change title
                // and units.
                $code=textField('code',20,'subject code');
                if (!validSubjectCode($code)) throw new DomainException('Subject code may hold 2–20 letters, numbers, spaces, dots or hyphens.');
                $title=textField('title',100,'subject title');
                $units=post('units');
                if (!validUnits($units)) throw new DomainException('Units must be a number above 0 and no more than 12.');
                $existingId=post('subject_id')==='' ? 0 : intId(post('subject_id'));
                if ($existingId) {
                    if (!findSubject($existingId)) throw new DomainException('That subject is not available.');
                    $clash=subjectByCode($code);
                    if ($clash && (int)$clash['id'] !== $existingId) throw new DomainException('Another subject already uses that code.');
                    query('UPDATE subjects SET code=?,title=?,units=? WHERE id=?',[$code,$title,$units,$existingId]);
                    flash('Subject updated.');
                } else {
                    if (subjectByCode($code)) throw new DomainException('A subject with that code already exists.');
                    query('INSERT INTO subjects (code,title,units) VALUES (?,?,?)',[$code,$title,$units]);
                    flash('Subject added.');
                }
                redirect('subjects');
            case 'deleteSubject':
                $subject=findSubject(intId(post('subject_id')));
                if (!$subject) throw new DomainException('That subject is not available.');
                $used=(int)one('SELECT (SELECT COUNT(*) FROM grades WHERE subject_id=?) + (SELECT COUNT(*) FROM attendance WHERE subject_id=?) n',
                    [(int)$subject['id'],(int)$subject['id']])['n'];
                if ($used > 0) throw new DomainException('That subject is used by '.$used.' record(s) and cannot be deleted.');
                query('DELETE FROM subjects WHERE id=?',[(int)$subject['id']]);
                flash('Subject deleted.');
                redirect('subjects');

            // ------------------------------------------------------ bulk import
            // Each import is one transaction: a bad row rejects the whole file,
            // naming the line, so a half-loaded class cannot happen.
            case 'importStudents': {
                $rows=parseCsv(uploadedCsv('file'),['student_number','display_name','section']);
                $created=[]; $updated=0;
                db()->beginTransaction();
                foreach ($rows as $row) {
                    $line=$row['_line'];
                    $number=trim((string)$row['student_number']);
                    $name=trim((string)$row['display_name']);
                    $section=trim((string)$row['section']);
                    if (!validStudentNumber($number)) throw new DomainException("Line $line: student ID must have 3–32 letters, numbers, hyphens or underscores.");
                    if ($name==='' || strlen($name)>120) throw new DomainException("Line $line: enter a student name of up to 120 bytes.");
                    if ($section==='' || strlen($section)>60) throw new DomainException("Line $line: enter a class / section of up to 60 bytes.");
                    if (preg_match('/[\x00-\x1F\x7F]/',$name.$section)) throw new DomainException("Line $line: the name or section holds a control character.");
                    $existing=one('SELECT s.id,s.user_id,s.student_number,s.section,u.display_name FROM students s JOIN users u ON u.id=s.user_id WHERE s.student_number=?',[$number]);
                    if ($existing) {
                        // Updating an existing student is only allowed for one of
                        // this teacher's own; somebody else's is left alone.
                        if (!teachesStudent((int)$existing['id'],$teacherId)) throw new DomainException("Line $line: $number belongs to another teacher.");
                        query('UPDATE users SET display_name=? WHERE id=?',[$name,(int)$existing['user_id']]);
                        query('UPDATE students SET section=? WHERE id=?',[$section,(int)$existing['id']]);
                        audit($teacherId,(int)$existing['id'],'import','student updated',$existing['display_name'].' / '.$existing['section'],"$name / $section","$name ($number)");
                        $updated++;
                        continue;
                    }
                    // A blank password column means "generate one", which is the
                    // normal case: the teacher hands them out from the result list.
                    $password=trim((string)($row['temporary_password'] ?? ''));
                    if ($password==='') $password=bin2hex(random_bytes(8));
                    if (!validPassword($password)) throw new DomainException("Line $line: temporary password must contain 12–72 bytes.");
                    query("INSERT INTO users (username,password_hash,role,display_name,must_change) VALUES (?,?,'student',?,1)",
                        [strtolower($number),password_hash($password,PASSWORD_DEFAULT),$name]);
                    $userId=(int)db()->lastInsertId();
                    query('INSERT INTO students (user_id,teacher_id,student_number,section) VALUES (?,?,?,?)',[$userId,$teacherId,$number,$section]);
                    $studentId=(int)db()->lastInsertId();
                    query('INSERT INTO student_teachers (student_id,teacher_id,is_adviser) VALUES (?,?,1)',[$studentId,$teacherId]);
                    audit($teacherId,$studentId,'import','student created',null,"$name / $number / $section","$name ($number)");
                    $created[]=['student_number'=>$number,'display_name'=>$name,'password'=>$password];
                }
                db()->commit();
                // Generated passwords are shown once, on the next page only.
                $_SESSION['importResult']=['type'=>'students','created'=>$created,'updated'=>$updated];
                flash(count($created).' student(s) created, '.$updated.' updated.');
                redirect('import');
            }
            case 'importAttendance': {
                $rows=parseCsv(uploadedCsv('file'),['student_number','date','status']);
                $termId=writeTermId();
                $owned=[]; foreach (studentList($teacherId) as $row) $owned[strtolower((string)$row['student_number'])]=$row;
                $codes=[]; foreach (subjectList() as $row) $codes[strtolower((string)$row['code'])]=$row;
                $saved=0;
                db()->beginTransaction();
                foreach ($rows as $row) {
                    $line=$row['_line'];
                    $key=strtolower(trim((string)$row['student_number']));
                    if (!isset($owned[$key])) throw new DomainException("Line $line: {$row['student_number']} is not one of your students.");
                    $date=trim((string)$row['date']);
                    if (!validDate($date)) throw new DomainException("Line $line: use a date of the form YYYY-MM-DD that is not in the future.");
                    $status=ucfirst(strtolower(trim((string)$row['status'])));
                    if (!in_array($status,ATTENDANCE_STATUSES,true)) throw new DomainException("Line $line: status must be Present, Late, Absent or Excused.");
                    $subjectCode=strtolower(trim((string)($row['subject'] ?? '')));
                    if ($subjectCode !== '' && !isset($codes[$subjectCode])) throw new DomainException("Line $line: no subject has the code \"{$row['subject']}\".");
                    $subject=$subjectCode==='' ? null : $codes[$subjectCode];
                    saveAttendanceRecord($teacherId,$owned[$key],$date,$status,$termId,
                        $subject ? (int)$subject['id'] : null, $subject['code'] ?? null);
                    $saved++;
                }
                db()->commit();
                $_SESSION['importResult']=['type'=>'attendance','saved'=>$saved];
                flash("$saved attendance record(s) saved into ".termLabel(findTerm($termId)).'.');
                redirect('import');
            }
            case 'importGrades': {
                $rows=parseCsv(uploadedCsv('file'),['student_number','subject','period','grade']);
                $termId=writeTermId();
                $owned=[]; foreach (studentList($teacherId) as $row) $owned[strtolower((string)$row['student_number'])]=$row;
                $codes=[]; foreach (subjectList() as $row) $codes[strtolower((string)$row['code'])]=$row;
                $saved=0;
                db()->beginTransaction();
                foreach ($rows as $row) {
                    $line=$row['_line'];
                    $key=strtolower(trim((string)$row['student_number']));
                    if (!isset($owned[$key])) throw new DomainException("Line $line: {$row['student_number']} is not one of your students.");
                    $subjectCode=strtolower(trim((string)$row['subject']));
                    if (!isset($codes[$subjectCode])) throw new DomainException("Line $line: no subject has the code \"{$row['subject']}\". Add it on the Subjects page first.");
                    $subject=$codes[$subjectCode];
                    $period=ucfirst(strtolower(trim((string)$row['period'])));
                    if (!in_array($period,GRADE_PERIODS,true)) throw new DomainException("Line $line: period must be Prelim, Midterm or Final.");
                    $grade=trim((string)$row['grade']);
                    if (!validGrade($grade)) throw new DomainException("Line $line: grade must be between 0 and 100 (up to two decimal places).");
                    $student=$owned[$key];
                    $before=one('SELECT grade FROM grades WHERE student_id=? AND subject_id=? AND period=? AND term_id=?',
                        [(int)$student['id'],(int)$subject['id'],$period,$termId]);
                    query('INSERT INTO grades (student_id,subject_id,term_id,period,grade) VALUES (?,?,?,?,?)
                        ON DUPLICATE KEY UPDATE grade=VALUES(grade)',[(int)$student['id'],(int)$subject['id'],$termId,$period,$grade]);
                    audit($teacherId,(int)$student['id'],'grade',"{$subject['code']} - $period",
                        $before?number_format((float)$before['grade'],2):null,number_format((float)$grade,2),studentLabel($student));
                    $saved++;
                }
                db()->commit();
                $_SESSION['importResult']=['type'=>'grades','saved'=>$saved];
                flash("$saved grade(s) saved into ".termLabel(findTerm($termId)).'.');
                redirect('import');
            }
            default: abortRequest(400,'Unknown action.');
        }
    } catch (DomainException $ex) {
        if (db()->inTransaction()) db()->rollBack(); flash($ex->getMessage(),'error'); redirect($fallback);
    } catch (PDOException $ex) {
        if (db()->inTransaction()) db()->rollBack();
        if (($ex->errorInfo[1] ?? 0) === 1062) { flash('That student ID or username is already in use.','error'); redirect($fallback); }
        throw $ex;
    }
}
