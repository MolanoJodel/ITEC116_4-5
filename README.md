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

The database builds itself on the first request: `student_monitor`, all eight tables and the sample data. Nothing is ever dropped or overwritten — an existing database is reused, the schema is installed only when it is missing, and later versions are applied as additive upgrades.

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
| Teacher | `teacher` | `TeacherDemo!2026` |
| Student | `2026-001` | `StudentDemo!2026` |

The administrator account exists for one purpose: issuing teacher invite codes. Use it first, because no teacher can register without a code from it.

These are local coursework credentials. Replace them before the system holds anything real, choose passwords of at least 12 characters, and keep real passwords out of this file.

The seeded student is Alex Reyes (BSIT 3-1), with sample attendance covering all four statuses and grades for two subjects.

## Roles

| Role | Can | Cannot |
|---|---|---|
| **Administrator** | Issue and revoke one-time teacher invite codes | See or change any student record; download anything |
| **Teacher** | Add, edit and delete their own students, attendance and grades; take section attendance; reset student passwords; download CSVs | See another teacher's students; issue invite codes |
| **Student** | View their own attendance, grades, progress and change history; change their own password | Edit or delete anything; download anything; create an account |

The administrator is deliberately confined to the **Teacher invites** module. Every student page, the attendance sheet and all downloads return 403 for that role, and `?page=dashboard` sends it back to the invites module.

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

**Administrator** — sign in → change the temporary password → **Teacher invites** → create a code → hand it over privately. That is the entire workspace.

**Teacher** — sign in → **Overview** (class metrics and the needs-attention watchlist) → **Students** (add, edit, delete) → **Attendance sheet** for a whole section in one save, or **Attendance** / **Grades** for a single record → **Progress summary** for one student, including the change history → download CSVs as needed.

**Student** — sign in with the credentials from the teacher → change the password → view attendance (with a date range filter), grades and progress, plus who changed their records and when. Everything is read-only. The student's identity comes from the session, never from an ID in the URL.

## Features

### Attendance

- Four statuses: **Present**, **Late**, **Absent**, **Excused**. Late counts as attendance; excused is recorded but left out of the rate.
- Rate = (Present + Late) ÷ (recorded days − excused days) × 100. Dates with no record are not assumed absent.
- The **attendance sheet** records one section for one date in a single save, pre-filled with each student's saved status, or Present where nothing is recorded yet. *Skip* leaves a student unrecorded, and saving replaces only that date.
- One record per student per date; saving the same date again updates it. Teachers can delete individual records.
- History can be filtered by date range.

### Grades

- Percentages from 0 to 100 with up to two decimals, across **Prelim**, **Midterm** and **Final**.
- Each subject shows a weighted mark — Prelim 30% · Midterm 30% · Final 40% — and a remark: **Passed** at 75 or above, **Failed** below it, or **Provisional** while a period is missing, in which case the mark is renormalised over the periods recorded so far.
- One grade per student per subject and period; saving the same combination again updates it. Teachers can delete individual grades.
- Both the weighted and unweighted figures are monitoring indicators, not an official GWA.

### Monitoring

- The teacher Overview shows students, present and absent today, class attendance rate, class average and a flagged count, plus a per-section breakdown.
- **Needs attention** lists any student below 80% attendance or below a 75 average. Both thresholds are the `RISK_RATE` and `RISK_AVERAGE` constants in `bootstrap.php`.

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
└── student-monitor.zip    # original packaged copy, nested layout
```

The zip keeps the original nested layout (`app/`, `public/assets/`, `database/`, `tests/`). This folder is the same code flattened into one directory, with those prefixes dropped from the require and asset paths.

## Testing

```
php -l index.php        # and bootstrap.php, actions.php, install.php, export.php
php validation.php      # 33 checks, no database required
php db-tests.php        # 33 checks against a throwaway database
node --check app.js     # if Node is installed
```

`validation.php` covers the pure functions: input validation, HTML escaping, the weighted-grade and remark rules, the attendance status policy, role landing pages, invite-code normalising and hashing, and the CSV quoting that blocks spreadsheet formula injection.

`db-tests.php` creates `student_monitor_test` — the name must end in `_test` or it refuses to run — lets `install.php` build the schema, then checks the install and re-install, the role enum and seeded administrator, the four-status column, attendance upserts, the rate policy, the date range filter, weighted grades from stored rows, the 0–100 constraint, duplicate student IDs, the class progress and watchlist queries, audit logging and its foreign keys, throttle pruning, the full invite lifecycle, student deletion cascading to attendance and grades while the history survives, and a first-release database upgrading all the way to the current schema. It drops the database afterwards.

Latest run on PHP 8.4 with MariaDB 10.4: all files lint clean, JavaScript parses, **33 of 33** validation checks and **33 of 33** database checks passing.

Authenticated HTTP tests over Apache additionally confirmed: the sign-in and forced-password-change flow for all three roles; the administrator confined to the invites module with 403 everywhere else; a code being issued, redeemed, then refused on reuse, revocation, expiry and guessing, with the throttle cutting in; a teacher creating a student, recording and deleting attendance and grades, and deleting the student after a typed confirmation, with a wrong confirmation refused; a second teacher getting 404 for the first teacher's records; and a student finding no download links, no delete controls and 403 from `export.php`, while still reading their own records.

See `manual-test-cases.md` for the browser checks.

## Scope and limits

Deliberate simplifications that keep the project aligned with the proposal:

- One assigned teacher per student
- One attendance record per day, not per subject
- One academic cycle — no school-year or semester filter
- No bulk upload or import
- No email recovery and no multi-factor authentication

A real multi-teacher deployment would need enrollment and subject assignments, term separation and formal provisioning.

### Before using real student data

This is local XAMPP coursework, not an audited production system. First: serve it over HTTPS; replace every seeded account and password; configure a least-privilege database user; point Apache's document root at a public-only directory; keep secrets outside the served tree; add backups and monitoring; agree a data-retention policy; and review your school's privacy rules. Do not expose XAMPP's `root` account or phpMyAdmin to the internet.

Two tables grow without bound and deserve a retention plan: `record_audit` gains a row per change, and `teacher_invites` keeps spent and expired codes as a provisioning record.
