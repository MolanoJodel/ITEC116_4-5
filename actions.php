<?php
// Saves one attendance record and logs the change. The caller owns the transaction
// and must already have verified that the teacher owns the student.
function saveAttendanceRecord(int $teacherId, array $student, string $date, string $status): void {
    $studentId = (int)$student['id'];
    $before = one('SELECT status FROM attendance WHERE student_id=? AND attendance_date=?',[$studentId,$date]);
    query('INSERT INTO attendance (student_id,attendance_date,status) VALUES (?,?,?) ON DUPLICATE KEY UPDATE status=VALUES(status)',[$studentId,$date,$status]);
    audit($teacherId,$studentId,'attendance',$date,$before['status'] ?? null,$status,studentLabel($student));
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
        clearSession();
        $_SESSION['userId']=(int)$account['id']; $_SESSION['authVersion']=(int)$account['auth_version']; $_SESSION['lastActivity']=time(); $_SESSION['csrf']=bin2hex(random_bytes(32));
        flash('Signed in successfully.'); redirect($account['must_change'] ? 'account' : homePage($account));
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
    // Teacher invites are the administrator's only module, and the only way a
    // teacher account can be created through the browser.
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
    requireRole($user,'teacher');
    $teacherId=(int)$user['id'];
    $fallback = match($action) { 'saveStudent','resetPassword','deleteStudent'=>'students','saveAttendance','deleteAttendance'=>'attendance','saveSheet'=>'sheet','saveGrade','deleteGrade'=>'grades',default=>'dashboard' };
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
                    query('UPDATE students SET student_number=?,section=? WHERE id=? AND teacher_id=?',[$studentNumber,$section,$id,$teacherId]);
                    audit($teacherId,$id,'profile','details',$existing['display_name'].' / '.$existing['student_number'].' / '.$existing['section'],"$name / $studentNumber / $section","$name ($studentNumber)");
                } else {
                    query("INSERT INTO users (username,password_hash,role,display_name,must_change) VALUES (?,?,'student',?,1)",[strtolower($studentNumber),password_hash(post('password'),PASSWORD_DEFAULT),$name]);
                    $userId=(int)db()->lastInsertId();
                    query('INSERT INTO students (user_id,teacher_id,student_number,section) VALUES (?,?,?,?)',[$userId,$teacherId,$studentNumber,$section]);
                    audit($teacherId,(int)db()->lastInsertId(),'profile','created',null,"$name / $studentNumber / $section","$name ($studentNumber)");
                }
                db()->commit(); flash($id?'Student information updated.':'Student account created. Share the temporary password privately.'); redirect('students');
            case 'resetPassword':
                $student=ownedStudent(intId(post('student_id')),$teacherId);
                if (!validPassword(post('password'))) throw new DomainException('Temporary password must contain 12–72 bytes.');
                query('UPDATE users SET password_hash=?,must_change=1,auth_version=auth_version+1 WHERE id=?',[password_hash(post('password'),PASSWORD_DEFAULT),$student['user_id']]);
                audit($teacherId,(int)$student['id'],'password','temporary password',null,'reset by teacher',studentLabel($student));
                flash('Temporary password set. Existing student sessions were invalidated.'); redirect('students',['edit'=>$student['id']]);
            case 'saveAttendance':
                $id=intId(post('student_id')); $student=ownedStudent($id,$teacherId);
                $date=post('attendance_date'); $status=post('status');
                if (!validDate($date)) throw new DomainException('Select a valid date that is not in the future.');
                if (!in_array($status,ATTENDANCE_STATUSES,true)) throw new DomainException('Select one of the available attendance statuses.');
                db()->beginTransaction();
                saveAttendanceRecord($teacherId,$student,$date,$status);
                db()->commit();
                flash('Attendance saved. An existing record for this date was updated.'); redirect('attendance',['student'=>$id]);
            case 'deleteAttendance':
                $id=intId(post('student_id')); $student=ownedStudent($id,$teacherId);
                $date=post('attendance_date');
                if (!validDate($date)) throw new DomainException('Select a valid date to remove.');
                $before=one('SELECT status FROM attendance WHERE student_id=? AND attendance_date=?',[$id,$date]);
                if (!$before) throw new DomainException('There is no attendance record on that date.');
                db()->beginTransaction();
                query('DELETE FROM attendance WHERE student_id=? AND attendance_date=?',[$id,$date]);
                audit($teacherId,$id,'attendance',$date,$before['status'],null,studentLabel($student));
                db()->commit();
                flash('Attendance record deleted.'); redirect('attendance',['student'=>$id]);
            case 'deleteGrade':
                $id=intId(post('student_id')); $student=ownedStudent($id,$teacherId);
                $subject=textField('subject',100,'subject'); $period=post('period');
                if (!in_array($period,GRADE_PERIODS,true)) throw new DomainException('Choose a valid grading period.');
                $before=one('SELECT grade FROM grades WHERE student_id=? AND subject=? AND period=?',[$id,$subject,$period]);
                if (!$before) throw new DomainException('There is no grade for that subject and period.');
                db()->beginTransaction();
                query('DELETE FROM grades WHERE student_id=? AND subject=? AND period=?',[$id,$subject,$period]);
                audit($teacherId,$id,'grade',"$subject - $period",number_format((float)$before['grade'],2),null,studentLabel($student));
                db()->commit();
                flash('Grade deleted.'); redirect('grades',['student'=>$id]);
            case 'deleteStudent':
                $student=ownedStudent(intId(post('student_id')),$teacherId);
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
                if (!validDate($date)) throw new DomainException('Select a valid date that is not in the future.');
                $marks=$_POST['status'] ?? [];
                if (!is_array($marks) || !$marks) throw new DomainException('No attendance was submitted.');
                if (count($marks) > 300) throw new DomainException('That is more students than one sheet can hold.');
                // Ownership is resolved once for the whole sheet, not per row.
                $owned=[]; foreach (studentList($teacherId) as $row) $owned[(int)$row['id']]=$row;
                $saved=0; $skipped=0;
                db()->beginTransaction();
                foreach ($marks as $studentId => $status) {
                    $studentId=filter_var($studentId,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                    if ($studentId === false || !isset($owned[$studentId])) throw new DomainException('The sheet contained a student who is not in your class.');
                    if (!is_string($status) || $status === 'Skip') { $skipped++; continue; }
                    if (!in_array($status,ATTENDANCE_STATUSES,true)) throw new DomainException('The sheet contained an invalid attendance status.');
                    saveAttendanceRecord($teacherId,$owned[$studentId],$date,$status);
                    $saved++;
                }
                db()->commit();
                flash("Attendance sheet saved: $saved recorded, $skipped left unmarked.");
                redirect('sheet',['section'=>post('section'),'date'=>$date]);
            case 'saveGrade':
                $id=intId(post('student_id')); $student=ownedStudent($id,$teacherId);
                $subject=textField('subject',100,'subject'); $period=post('period'); $grade=post('grade');
                if (!in_array($period,['Prelim','Midterm','Final'],true)) throw new DomainException('Choose a valid grading period.');
                if (!validGrade($grade)) throw new DomainException('Grade must be between 0 and 100 (up to two decimal places).');
                $before=one('SELECT grade FROM grades WHERE student_id=? AND subject=? AND period=?',[$id,$subject,$period]);
                db()->beginTransaction();
                query('INSERT INTO grades (student_id,subject,period,grade) VALUES (?,?,?,?) ON DUPLICATE KEY UPDATE grade=VALUES(grade)',[$id,$subject,$period,$grade]);
                audit($teacherId,$id,'grade',"$subject - $period",$before?number_format((float)$before['grade'],2):null,number_format((float)$grade,2),studentLabel($student));
                db()->commit();
                flash('Grade saved. An existing subject and period was updated.'); redirect('grades',['student'=>$id]);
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
