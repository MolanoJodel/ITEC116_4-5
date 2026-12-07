# Manual acceptance tests (run after XAMPP setup)

These are expected results, not claims of completed database tests. Use fictional records only. Start with a fresh demo database and change all three temporary passwords (`admin`, `teacher`, `2026-001`).

| ID | Steps | Expected result |
|---|---|---|
| T01 | Log in as teacher; open Students; create `2026-002`, a fictional name, section and temporary password; edit name and section. | Student profile appears; changes persist after refresh; login account is linked. |
| T02 | Attendance → choose that student → save Present for today → save Absent for the same date. | One record remains for the date; status updates; summary shows 0 present, 1 absent, 0% rate. |
| T02b | Attendance → save Late for one date and Excused for another. | Late counts toward the rate; the excused day is listed but excluded from the denominator, so the rate ignores it. |
| T03 | Grades → same student → ITEC 116, Prelim, 88 → update to 92.5. | One grade for the subject/period remains; grade and average show 92.50. |
| T04 | Log out; sign in as `2026-002` with temporary password; change password; visit dashboard and summary. | Only that student's attendance and grades appear; no teacher navigation or edit form. |
| T05 | Teacher creates a second student. Log in as first student and append `&student=1` to `?page=summary`. Also open `?page=students`. | The summary still shows the logged-in student only; Students route returns 403. |
| T06 | Attempt to submit a teacher-only POST while signed in as student, with that session's valid CSRF token. | Server returns 403; records unchanged. |
| T07 | Use browser dev tools to remove/change CSRF token before submitting a form. | Server returns 403; records unchanged. |
| T08 | Try a duplicate student ID; a future attendance date; a grade above 100. For the latter two, bypass browser validation using dev tools to test PHP. | Server rejects the change; no duplicate/orphan records and no invalid values are stored. |
| T09 | Enter a name such as `<img src=x onerror=alert(1)>` (or an SQL-looking string) as test data. | Value appears as text, no script execution or SQL modification. |
| T10 | Reset a student's password while they are logged in elsewhere; request another page in that student session. | Old session cannot access records; new temporary password requires change. |
| T11 | Sign out, then request a protected URL directly. | Redirect to login; no protected records. |
| T12 | Attempt 9 incorrect logins on one existing demo account within 15 minutes. | Account throttled; wait for window expiry before further login tests. |
| T13 | Disable JavaScript, log in, and navigate using the sidebar. | Core forms and links work; enhancements such as search and password toggle are unavailable. |
| T14 | Stop MySQL and submit a valid login form. | Generic error page; no database details or stack trace revealed. Restart MySQL afterward. |
| T15 | Attendance sheet → pick a section and date → use All present, change one row to Absent and one to Skip → save. | Flash reports how many were recorded and how many were skipped; reloading the sheet shows the saved statuses pre-selected and the skipped student unrecorded for that date. |
| T16 | Save the same sheet again for the same date with different statuses. | Each student still has exactly one record for the date, holding the new status. |
| T17 | Overview → read the needs-attention panel after recording enough absences for one student. | That student is listed with an Attendance flag once the rate drops below 80%; the section table totals match. |
| T18 | Grades → record Prelim and Midterm only, then add Final. | Remark reads Provisional while a period is missing, then Passed or Failed once all three exist; the weighted mark uses 30/30/40. |
| T19 | Progress summary → read the change history after editing attendance and a grade. | Each change is listed with the previous and new value and the account that made it; re-saving the same value adds no row. |
| T20 | Download each CSV (attendance, grades, class progress) and open them in a spreadsheet. | Files download as CSV; a student name entered as `=1+1` appears as text, not a formula result. |
| T21 | While signed in as a student, open `export.php?type=progress` and `?page=sheet` directly. | Both return 403; `export.php?type=attendance` returns only that student's own records. |
| T22 | Run `php create-teacher.php newteacher "New Teacher"` from the XAMPP shell, then sign in as that account. | Account is created, must change its temporary password at first sign-in, and sees no other teacher's students. |
| T23 | Open `create-teacher.php` in a browser. | Returns 403 with a CLI-only message; no account is created. |
| T24 | On a database created by the first release, open any page as a teacher. | The app upgrades the schema in place: Late/Excused become selectable and the change history appears, with existing records intact. |
| T25 | Teacher invites → create an invite code. Reload the page. | The code is shown once in a highlighted panel and listed as Unused; after the reload the code itself is gone and cannot be shown again. |
| T26 | Open `?page=register` in a private window, enter the code with a new username, name and password. | Account is created, redirects to sign-in, and the new teacher signs in with no forced password change and an empty student list. |
| T27 | Try the same code a second time. Then try a made-up 32-character code. | Both are refused with the same generic message; no account is created. |
| T28 | Create an invite, revoke it from the list, then try to use it. | Revoked code is refused; the row disappears from the list. |
| T29 | As a second teacher, try to revoke the first teacher's invite by editing `invite_id` in dev tools. | Server reports the code is not available to revoke; the other teacher's code is untouched. |
| T30 | Submit the registration form about a dozen times with wrong codes from one machine. | Attempts are throttled with a wait message after ten tries in 15 minutes; no account is created. |
| T31 | While signed in as a student, open `?page=invites`, and post `createInvite` with a valid CSRF token. | Both return 403; no invite is created, and no invite link appears in the student sidebar. |
| T32 | While signed in, open `?page=register`. Also check the sign-in page for a sign-up link. | Signed-in users are redirected to their dashboard; the sign-in page contains no link to registration. |
| T33 | Set `invite_local_only` (or `MONITOR_INVITE_LOCAL_ONLY=1`) and submit the registration form from another computer on the network. | Returns 403 from the other machine; registration still works at the server itself. |
| T34 | Sign in as `admin` with the default password. | Forced password change, then the Teacher invites module; the sidebar holds Teacher invites, School year, Password recovery and My account, and nothing about students. |
| T35 | As the administrator, open `?page=students`, `?page=attendance`, `?page=grades`, `?page=sheet` and `export.php?type=progress`. Also open `?page=dashboard`. | The first five return 403; `?page=dashboard` redirects back to Teacher invites. |
| T36 | As a teacher, open `?page=invites` and post `createInvite` with a valid CSRF token. | Both return 403; no invite is created, and no invites link appears in the teacher sidebar. |
| T37 | As a teacher, create a student, then sign in as that student and look for any download button or delete control. | None appear; `export.php?type=attendance` returns 403 for the student while their records are still readable in the app. |
| T38 | As a teacher, delete one attendance record and one grade from the tables. | Only that row disappears; the remaining records and the student's other data are untouched; the change history shows the old value removed. |
| T39 | As a teacher, open a student for editing and submit the delete form with the wrong student ID typed, then with the correct one. | The wrong ID is refused with a message; the correct one deletes the profile, its login and all attendance and grades, and the student can no longer sign in. |
| T40 | After that deletion, open another student's Progress summary and the change history. | The deleted student's entries are gone from this student's history; in the database they remain with a null student link, the deleted student's name and a `profile / deleted` entry naming the teacher. |
| T41 | As a second teacher, try to open or delete the first teacher's student by editing `student_id` in dev tools. | Returns 404; the other teacher's records are unchanged. |
| T42 | As the administrator, open School year, add `2027-2028` `2nd`, then make it active. | Both terms are listed, exactly one shows Active, and the term picker in the top bar now offers both. |
| T43 | Add `2027-2028` `2nd` a second time. Then try `2026-2026` and `2026` as the school year. | All three are refused with a message; no duplicate or malformed term is created. |
| T44 | As a teacher, pick one term, record a grade, switch to the other term and open the same student's Grades. | The grade appears only under the term it was saved in; the other term shows no grades. Choosing All terms shows both. |
| T45 | In the second term, record the same subject and period as in the first, with a different mark. | Both records exist, one per term, and neither overwrites the other. |
| T46 | As a teacher, open Subjects, add `ITEC 117` with 5 units, then edit it to 1.5 units. | The subject appears in the grade and attendance pickers; the change persists after refresh. |
| T47 | Try to add a second subject with the code `ITEC 117`. Then try units of 0, 13 and 3.25. | Each is refused with a message; no subject is created or changed. |
| T48 | Give one student a complete set of grades in a 5-unit subject and a 1-unit subject, then read the GWA. | The GWA moves towards the 5-unit subject rather than sitting midway, and the Units figure shows 6.0. |
| T49 | Delete a subject that has no grades, then try to delete one that has. | The unused one is removed; the used one is refused with the number of records that depend on it. |
| T50 | Attendance -> same student and date -> save Present for Whole day, then save Absent for one subject. | Two records exist for that date; the history shows one as Whole day and one with the subject code. |
| T51 | Save a whole-day record twice for the same date, then a subject record twice for the same date and subject. | Each pair leaves exactly one record, holding the newer status. No duplicate row appears. |
| T52 | Attendance sheet -> choose a subject -> All present -> save. Reload the sheet with Whole day selected. | The subject sheet saves against that subject; the whole-day sheet is still unrecorded for that date. |
| T53 | As a teacher, open a student you advise, add a second teacher as co-teacher, then sign in as that teacher. | The co-teacher sees the student in their list and Overview, and can record attendance and grades for them. |
| T54 | As that co-teacher, open the student's edit page and look for the team controls and the delete form. | Neither appears; posting `addTeacher`, `removeTeacher` or `deleteStudent` with a valid CSRF token returns 403. |
| T55 | As the adviser, remove the co-teacher. Then sign in as that teacher and open the student by id. | The student is gone from their list, and the direct URL returns 404. |
| T56 | Bulk import -> students -> upload a CSV with three new rows, leaving `temporary_password` blank. | Three students are created, and their generated passwords are listed once on the result page. Each must change it at first sign-in. |
| T57 | Upload a students CSV whose third row has a bad student ID, then one with a student another teacher owns. | Both are refused naming the line; no row from either file is saved. |
| T58 | Upload a grades CSV naming a subject code that does not exist, then one that is valid. | The first is refused naming the line and the code; the second saves into the term shown in the bar. |
| T59 | As the administrator, issue a recovery code for a teacher. Reload the page. | The code is shown once in a highlighted panel and listed as Unused; after the reload the code itself is gone. |
| T60 | Open `?page=recover` in a private window and redeem that code with the teacher's username and a new password. Try the same code again. | The first attempt sets the password and redirects to sign-in; the second is refused with the same generic message. |
| T61 | Redeem a recovery code for an account that had two-factor on, then sign in. | No code is asked for: recovery cleared the second factor, and My account shows two-factor off. |
| T62 | Try a recovery code with the wrong username, and one that has expired. | Both are refused with the same message; neither password changes. |
| T63 | My account -> Set up two-factor -> add the key to an authenticator app -> enter the code shown. | Two-factor reads On. Sign out and in again: the password is accepted, then a code is asked for. |
| T64 | At the two-factor step, enter a wrong code, then the right one. Then start a sign-in and wait six minutes before entering a code. | The wrong code is refused and the right one signs in; the stale attempt is rejected and sends you back to sign-in. |
| T65 | Turn two-factor off with the wrong password, then with the right one. | The wrong password is refused; the right one turns it off and the next sign-in asks for no code. |
| T66 | While signed in as a student, open `?page=subjects`, `?page=import`, `?page=terms` and `?page=recovery`. | All four return 403. The student sidebar offers none of them. |
| T67 | While signed in as a teacher, open `?page=terms` and `?page=recovery`; as the administrator, open `?page=subjects` and `?page=import`. | All four return 403 for the role that should not have them. |
| T68 | On a database created by the previous release, open any page as a teacher. | The app upgrades in place: existing grades become real subjects, every record joins a created term, the single teacher becomes the adviser, and no record is lost. |
