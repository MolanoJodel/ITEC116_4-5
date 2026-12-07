# ClassTrack — Student Attendance and Academic Progress Monitoring System

An ITEC 116 project built with HTML, CSS, JavaScript, PHP (PDO) and MySQL/MariaDB. No frameworks, no CDN, nothing to install with a package manager. Student information, attendance and grades are joined through relational keys, and three roles — administrator, teacher and student — share one sign-in page.

**Contents:** [Requirements](#requirements) · [Install](#install) · [Default accounts](#default-accounts) · [Roles](#roles) · [How accounts are created](#how-accounts-are-created) · [Daily use](#daily-use) · [Features](#features) · [Security](#security) · [Project files](#project-files) · [Testing](#testing) · [Scope and limits](#scope-and-limits)

---

## Requirements

- XAMPP with Apache and MySQL/MariaDB running
- PHP 8.1 or newer with `pdo_mysql` enabled (checked on PHP 8.4 and MariaDB 10.4)
- A database user with `CREATE` privileges on first run; XAMPP's default `root` has them

## Install

1. Copy this folder into `C:\xampp\htdocs\`.
2. Start **Apache** and **MySQL** from the XAMPP Control Panel.
3. Open the app in a browser, for example `http://localhost/Itec_116_Project/ITEC116_4-5/`.
4. Sign in with one of the [default accounts](#default-accounts) and set a new password when prompted.

The database builds itself on the first request: `student_monitor`, all twelve tables and the sample data. Nothing is ever dropped or overwritten — an existing database is reused, the schema is installed only when it is missing, and later versions are applied as additive upgrades.

To install by hand instead, open `http://localhost/phpmyadmin/` → **Import** → choose `setup.sql` → **Import**. Either route runs the same file, and running it twice is safe.

### Changing the database settings

Edit `config.php`, or set these environment variables:

| Variable | Default | Purpose |
|---|---|---|
| `MONITOR_DB_HOST` | `127.0.0.1` | Database host |
| `MONITOR_DB_PORT` | `3306` | Database port |
| `MONITOR_DB_NAME` | `student_monitor` | Database name |
| `MONITOR_DB_USER` | `root` | Database user |
| `MONITOR_DB_PASS` | *(empty)* | Database password |
| `MONITOR_INVITE_LOCAL_ONLY` | *(off)* | `1` restricts teacher registration to the server machine |

Never put real database credentials in a directory the web server serves.

## Default accounts

The installer seeds one account per role. **Every one must set a new password at first sign-in**, and all three sign in on the same page — the account decides what appears afterwards.

| Role | Username | Temporary password |
|---|---|---|
| **Administrator** | `admin` | `AdminDemo!2026` |

The administrator account exists for one purpose: issuing teacher invite codes. Use it first, because no teacher can register without a code from it.

These are local coursework credentials. Replace them before the system holds anything real, choose passwords of at least 12 characters, and keep real passwords out of this file.

The seeded student is Alex Reyes (BSIT 3-1), with sample attendance covering all four statuses and grades for two subjects.

## Roles

| Role | Can | Cannot |
|---|---|---|
| **Administrator** | Issue and revoke teacher invite codes; add school years and semesters and set the active one; issue one-time password recovery codes | See or change any student record; download anything |
| **Teacher** | Add, edit and delete students they hold, with attendance and grades; take section attendance; add co-teachers to their own students; manage the shared subject list; bulk-import from CSV; reset student passwords; download CSVs | See a student no one has given them; issue invite codes; manage terms |
| **Student** | View their own attendance, grades, progress and change history for any term; change their own password | Edit or delete anything; download anything; create an account |

The administrator is confined to provisioning — **Teacher invites**, **School year** and **Password recovery**. Every student page, the attendance sheet and all downloads return 403 for that role, and `?page=dashboard` sends it back to the invites module.

Any signed-in account can turn on **two-factor sign-in** for itself from *My account*.

## How accounts are created

Nobody signs up freely. Each role is created by the one above it.

### Administrator → teacher, by invite code

1. The administrator signs in, opens **Teacher invites** and creates a code. It is random (16 bytes shown as 32 hex characters), displayed **once**, and stored only as a SHA-256 hash, so the table never holds a usable code. It expires after 7 days, and the administrator may hold 20 unused codes at a time.
2. The code goes to the teacher privately — in person, or through a channel students cannot read.
3. The teacher follows **Register an account** on the sign-in page, enters the code and chooses their own username, name and password. Since they choose it themselves, there is no temporary password to change.
4. Unused codes can be revoked from the same page, and only the administrator who issued a code can see or revoke it.

`php create-teacher.php <username> "<Full name>"` remains a command-line fallback. It refuses to run over HTTP, so it adds no attack surface.

### Teacher → student, by hand

The teacher creates the student on the **Students** page and gives them a temporary password privately. The student ID becomes the username (case-insensitive), and the student must change that password at first sign-in.

### Why students cannot register themselves

Hiding a link would not achieve this — anyone can type a URL. So the registration page is linked openly from the sign-in page and gated by a secret instead.

- The form is useless without an unused code, and students are never given one.
- The form only ever creates teachers. No field selects a role, so nobody can register as anything else.
- Codes are single-use. Redemption claims the row with `SELECT … FOR UPDATE` and `UPDATE … WHERE used_by IS NULL` inside a transaction, so two people cannot spend one code.
- Registration is rate limited by source IP through the same table as sign-in — 10 attempts per 15 minutes — so codes cannot be found by guessing.
- Only the administrator can issue codes. A teacher who tries, through the page or by posting the action directly, gets 403.
- Optional: set `invite_local_only` in `config.php` (or `MONITOR_INVITE_LOCAL_ONLY=1`) to accept registration only from the machine running the server. Useful on a classroom LAN; leave it off when teachers register from their own computers.

A code posted in a class group chat is a teacher account for whoever reads it first.

## Daily use

**Administrator** — sign in → change the temporary password → **School year** (add the current term and make it active) → **Teacher invites** (create a code and hand it over privately) → **Password recovery** when a teacher is locked out. That is the entire workspace.

**Teacher** — sign in → pick the term in the bar at the top → **Overview** (class metrics and the needs-attention watchlist) → **Subjects** (the shared list and its units) → **Students** (add, edit, delete, and add co-teachers) → **Attendance sheet** for a whole section in one save, for the whole day or one subject, or **Attendance** / **Grades** for a single record → **Bulk import** to load a class from CSV → **Progress summary** for one student, including the change history → download CSVs as needed.

**Student** — sign in with the credentials from the teacher → change the password → view attendance (with a date range filter), grades and progress, plus who changed their records and when. Everything is read-only. The student's identity comes from the session, never from an ID in the URL.

## Features

### School year and semester

- Every attendance record and grade belongs to a **term**: a school year plus 1st, 2nd or Summer.
- The administrator adds terms and marks one active. Everyone else picks the term they are working in from the bar at the top of every page, and that choice follows them through the pages, the figures and the CSV downloads.
- Choosing **All terms** shows a student's whole history. Writing always lands in a real term, never in "all".
- The same subject and period can therefore be graded again in a later term without colliding with the old record.

### Subjects

- A shared list of subjects, each with a **code**, a **title** and **units**. Teachers maintain it; a subject already carrying grades or attendance cannot be deleted.
- Grades are entered against a subject from the list rather than typed as free text, so two spellings can no longer become two subjects.
- Units decide each subject's share of the **GWA**.

### Attendance

- Records are kept per student per date, either for the **whole day** or for **one subject**. Both can exist on the same date, and one date and subject holds exactly one record.
- Four statuses: **Present**, **Late**, **Absent**, **Excused**. Late counts as attendance; excused is recorded but left out of the rate.
- Rate = (Present + Late) ÷ (recorded days − excused days) × 100. Dates with no record are not assumed absent.
- The **attendance sheet** records one section for one date in a single save, pre-filled with each student's saved status, or Present where nothing is recorded yet. *Skip* leaves a student unrecorded, and saving replaces only that date.
- One record per student per date; saving the same date again updates it. Teachers can delete individual records.
- History can be filtered by date range.

### Grades

- Percentages from 0 to 100 with up to two decimals, across **Prelim**, **Midterm** and **Final**.
- Each subject shows a weighted mark — Prelim 30% · Midterm 30% · Final 40% — and a remark: **Passed** at 75 or above, **Failed** below it, or **Provisional** while a period is missing, in which case the mark is renormalised over the periods recorded so far.
- One grade per student, subject, period **and term**; saving the same combination again updates it. Teachers can delete individual grades.
- The overall figure is a **unit-weighted GWA**: each subject's mark counts in proportion to its units. The unweighted mean of all grade rows is still shown beside it.

### Monitoring

- The teacher Overview shows students, present and absent today, class attendance rate, class average and a flagged count, plus a per-section breakdown.
- **Needs attention** lists any student below 80% attendance or below a 75 average. Both thresholds are the `RISK_RATE` and `RISK_AVERAGE` constants in `bootstrap.php`.

### Co-teachers

- A student can be held by several teachers. The one who created the record is the **adviser**; the adviser can add and remove co-teachers from the student's edit page.
- Every teacher on the team sees and edits the same records. Only the adviser can change the team or delete the student.
- Access is a membership lookup, not a match on a single owner column, so a teacher nobody has added still gets 404.

### Bulk import

- CSV upload for **students**, **attendance** and **grades**, from the *Bulk import* page.
- Up to 500 rows and 256 KB per file. The header row names the columns; everything is validated before anything is written.
- Each import is one transaction: a bad row rejects the whole file and names the line, so a half-loaded class cannot happen.
- A student row with no password gets a generated one, shown **once** on the result page for the teacher to hand out.

### Account recovery and two-factor sign-in

- There is no email on this system, so recovery is **offline**: the administrator issues a one-time code, valid 24 hours, shown once and stored only as a SHA-256. The owner redeems it on *Recover your password* with their username and a new password.
- Redeeming a code also clears that account's second factor, since whoever lost the password has usually lost the authenticator too.
- Any account can turn on **TOTP two-factor sign-in** (RFC 6238, 30-second steps, six digits, one step of clock drift allowed). The secret is shown once during setup and only stored after a correct code proves the app holds it too. Turning it off asks for the password.

### Change history

- Every attendance, grade, profile and password change is logged with the account that made it, the previous value and the new one. Unchanged values are not logged.
- A teacher and the student concerned can both read it.
- Deleting a student removes the profile, its login account and all attendance and grades in one transaction, after the teacher types the student ID to confirm. A teacher can only delete their own students. The history survives: those entries keep the student's name and ID, and gain a `profile / deleted` record naming who removed them.

### CSV export

- Covers one student, one section, or the whole class progress table, with an optional attendance date range.
- **Teachers only.** Students can read their records in the app but cannot download them, and the administrator has no access to student records at all.
- A teacher can export only their own students.

## Security

| Layer | Implementation |
|---|---|
| **Second factor** | TOTP verified in constant time across the allowed drift window, with its own 8-attempt throttle. A password alone never creates a session for an account that has it on: only a 5-minute pending marker, which cannot be completed later. |
| **Recovery codes** | Administrator-issued, single use, 24-hour expiry, stored only as a SHA-256, claimed with `SELECT … FOR UPDATE` inside a transaction, throttled by source IP, and refused with one message whatever the reason. |
| **Imports** | The uploaded file is read, never stored. Size, row count, UTF-8 and every field are checked before the transaction, ownership is resolved per row, and a single bad row rolls the whole file back. |
| **PHP** | Password hashing and verification; role and record-ownership checks; server-side validation; CSRF verification on every POST; sign-in rate limits by account (8) and IP (40) per 15 minutes, with expired windows pruned automatically; sessions regenerated at sign-in and sign-out; 30-minute idle timeout; a credential change invalidates other sessions; forced temporary-password change; POST-only state changes; generic error pages with the detail sent to the server log. |
| **Roles** | Teacher registration needs a single-use invite code, is throttled by source IP, never reads a role from the form, and can be restricted to the server machine. Issuing codes is administrator-only; downloads are teacher-only. The attendance sheet resolves ownership once for the whole roster and rejects the entire sheet if any row names a student the teacher does not own. Deleting a student requires ownership plus a typed confirmation of the student ID. |
| **Database** | Native PDO prepared statements; foreign keys; unique indexes; a check constraint on grades; transactions for linked account and profile changes, multi-row sheet saves and deletions. `teacher_invites` stores only each code's SHA-256 with its issuer, expiry and redeeming account. `record_audit.student_id` is nullable with `ON DELETE SET NULL`, so deleting a student cannot erase the record of who changed what. The installer validates the configured database name as an identifier, creates tables only with `IF NOT EXISTS`, seeds with `INSERT IGNORE`, and holds a named lock so concurrent requests cannot install or upgrade twice. |
| **HTML** | Required fields, types, patterns, length and grade/date bounds; no role selector on any form, including registration; escaped output; autocomplete hints. |
| **JavaScript** | Password confirmation, duplicate-submit prevention, action confirmations, `textContent`-based updates; no passwords or tokens in `localStorage`. |
| **Spreadsheets** | Exported cells beginning with `=`, `+`, `-` or `@` are quoted, so a value such as `=cmd\|calc` cannot run as a formula in Excel; control characters are stripped and embedded quotes doubled. |
| **Browser/server** | CSP blocks inline and third-party scripts; frame protection; `no-store` caching; HttpOnly/SameSite cookies; Secure cookie and HSTS when HTTPS is active; Apache denies directory browsing. |

HTML and JavaScript are not authentication systems — they run on an untrusted client. PHP is the authority for identity, access control and every database write. CSS is presentation only. Client-side checks are repeated server-side wherever they matter.

## Project files

```
ITEC116_4-5/
├── index.php              # routes, page structure and all dashboards
├── bootstrap.php          # sessions, headers, validation, queries, access checks
├── actions.php            # sign-in/out, registration, invites, records, deletions
├── install.php            # creates the database, schema and later upgrades
├── config.php             # database settings
├── export.php             # CSV downloads (teachers only)
├── create-teacher.php     # CLI teacher provisioning, no web route
├── setup.sql              # schema and seeded accounts/data
├── style.css              # responsive styles and animations
├── app.js                 # interaction and client-side validation
├── validation.php         # CLI tests, no database needed
├── db-tests.php           # CLI tests against a throwaway database
├── manual-test-cases.md   # browser acceptance tests
├── README.md              # this file
├── figures/               # the three workflow diagrams, as .svg and .png
├── ITEC_116_Final_Project_Documentation.docx   # the submitted documentation
└── student-monitor.zip    # original packaged copy, nested layout
```

The zip keeps the original nested layout (`app/`, `public/assets/`, `database/`, `tests/`). This folder is the same code flattened into one directory, with those prefixes dropped from the require and asset paths.

## Testing

```
php -l index.php        # and bootstrap.php, actions.php, install.php, export.php
php validation.php      # 53 checks, no database required
php db-tests.php        # 55 checks against a throwaway database
node --check app.js     # if Node is installed
```

`validation.php` covers the pure functions: input validation, HTML escaping, the weighted-grade and remark rules, the unit-weighted GWA, the attendance status policy, role landing pages, school-year and subject validation, the term SQL fragment, invite-code and recovery-code normalising and hashing, TOTP (checked against the RFC 6238 test vector, including drift), CSV import parsing and its caps, and the CSV quoting that blocks spreadsheet formula injection.

`db-tests.php` creates `student_monitor_test` — the name must end in `_test` or it refuses to run — lets `install.php` build the schema, then checks the install and re-install, the role enum and seeded administrator, the four-status column, attendance upserts, the rate policy, the date range filter, weighted grades from stored rows, the 0–100 constraint, duplicate student IDs, the class progress and watchlist queries, audit logging and its foreign keys, throttle pruning, the full invite lifecycle, student deletion cascading to attendance and grades while the history survives, and a first-release database upgrading all the way to the current schema. It also covers the newer schema: terms and the one-active-term rule, term filtering and re-grading the same subject in another term, subject units and the GWA they produce, per-subject attendance alongside whole-day records with the generated key that makes the unique index work, co-teacher access and the adviser marker, and the recovery-code lifecycle. It drops the database afterwards.

Latest run on PHP 8.2 with MySQL on localhost: all files lint clean, JavaScript parses, **53 of 53** validation checks and **55 of 55** database checks passing, including a first-release database upgrading all the way to the current schema.

Authenticated HTTP tests over Apache additionally confirmed: the sign-in and forced-password-change flow for all three roles; the administrator confined to the invites module with 403 everywhere else; a code being issued, redeemed, then refused on reuse, revocation, expiry and guessing, with the throttle cutting in; a teacher creating a student, recording and deleting attendance and grades, and deleting the student after a typed confirmation, with a wrong confirmation refused; a second teacher getting 404 for the first teacher's records; and a student finding no download links, no delete controls and 403 from `export.php`, while still reading their own records.

See `manual-test-cases.md` for the browser checks.

## Scope and limits

The proposal asked for one useful workflow, and the scope was kept to that: record attendance and grades, and show who is falling behind. Everything below is absent by decision, not by oversight. It is listed in full so nobody expects a feature that is not there, and so the next group has a ready backlog.

| Area | Not in this version |
|---|---|
| **Academic calendar** | School years and semesters exist, but there is no class schedule, timetable or holiday calendar — a suspended class is simply left unrecorded. A term is never deleted or archived, and nothing is rolled over from one term to the next. |
| **Subjects** | Subjects are a real list with codes and units, but there is no enrolment: any subject can be graded for any student. No prerequisites, no curriculum, and no per-term subject offering. |
| **Grading** | Three periods with fixed 30 / 30 / 40 weights. No components inside a period (quizzes, exams, projects, class standing), no letter or point equivalents, no Incomplete or Dropped marks. Grades are entered one student, subject and period at a time — there is no class grade sheet to match the attendance sheet. |
| **Attendance** | Records are per day or per subject, but not per class period on a timetable. No time-in or time-out, no half-day, no excuse-letter attachment, and no automatic excusing from a holiday list. |
| **Enrollment and teachers** | Several teachers can hold a student, but the assignment is to the student as a whole, not per subject. There is no screen for handing the adviser role to someone else, and `section` is still text on the student record rather than a real section, so renaming one means editing every student in it. |
| **Managing accounts** | The administrator can issue recovery codes but has no user list, and no way to rename, suspend or remove a teacher, or reassign that teacher's students. Students cannot edit their own name or section. |
| **Sign-in and recovery** | No email, so recovery depends on an administrator handing over a code in person, and no address is ever verified. Two-factor has no printed backup codes — losing the authenticator means asking for a recovery code. No CAPTCHA, no permanent lockout (only the 15-minute throttle), and no screen where a user can see or end their other sessions. |
| **Notifications** | The system never sends anything. A student is not told when they are flagged, when a grade changes or when their password is reset. No email, no SMS, no in-app alert, and no parent or guardian access. |
| **Getting data in** | Students, attendance and grades import from CSV, but subjects and terms do not, and there is no link to a registrar or student-information system and no REST API. An import updates or inserts; it never deletes. |
| **Deleting and correcting** | Deletions take effect at once and cannot be undone: no recycle bin, no archive, no restore. A student who believes a record is wrong has no way to flag it — there is no request-a-correction workflow. The change history records what was removed but cannot bring it back. |
| **Lists and reports** | No pagination, no column sorting and no server-side search; every list is rendered in full and the search box only filters the rows already on the page, so a large class will feel slow. Output is the on-screen tables and CSV — no PDF, no printable report card or class record, no charts. |
| **Change history** | `auditTrail()` returns only the 20 most recent changes for a student. No filter, no paging, no export. |
| **Settings** | The risk thresholds (`RISK_RATE` 80, `RISK_AVERAGE` 75), `GRADE_WEIGHTS`, `PASSING_GRADE`, the invite and recovery lifetimes, the import caps (`IMPORT_MAX_ROWS`, `IMPORT_MAX_BYTES`), the TOTP settings and the time zone (`Asia/Manila`) are constants in `bootstrap.php` and `config.php`. There is no settings screen: changing any of them means editing the code. |
| **Operations** | No backup, restore or retention routine. `record_audit` gains a row per change, and `teacher_invites` and `password_resets` keep every spent and expired code; none of them is ever pruned. No in-app error log or monitoring, no scheduled jobs, and no continuous integration — the suites and the browser cases are run by hand. |
| **Platform** | One XAMPP server on a local network. English only, one time zone, one theme. The pages are responsive, but there is no mobile app, no offline mode, and no formal accessibility audit. |

A real deployment would need per-subject enrolment, a timetable and formal provisioning before anything else on that list.

### Before using real student data

This is local XAMPP coursework, not an audited production system. Before it holds a real student's records:

- Serve it over HTTPS, so the session cookie is marked Secure and HSTS is sent.
- Replace every seeded account and password, and use passwords of at least 12 characters.
- Give the application a least-privilege database user — never XAMPP's `root` — and keep `config.php` outside the directory the web server serves.
- Point Apache's document root at a public-only directory, and do not expose phpMyAdmin to the internet.
- Add scheduled backups, a restore drill, and a retention plan for `record_audit`, `teacher_invites` and `password_resets`, which all grow without bound.
- Agree a data-retention policy and review your school's privacy rules before any real name is entered.
