# Implementation prompt: MIS data integration and adaptive import engine

> Written against `main` at `37bcd73a` (2026-12-24). Section 3 lists facts read from the code on that date. Re-check them before relying on them.

## Inputs to fill in before starting

| Input | Value |
|---|---|
| Sample CORs | One seen (scan). Still needed: at least 4 more, from different programs and year levels, with an irregular student and a class that meets at two different times: `<folder>` |
| Sample Enrollment Master Lists (the "teacher masterlist") | One seen (`.xls`). Still needed: the same term as the CORs, a list longer than one printed page, one from another program, and one with `Time2`/`Day2`/`Room2`, if any exist: `<folder>` |
| Any other MIS export seen so far | none |
| MIS contact who can answer format questions | `<role, or "none">` |

Section 3A describes the two documents already seen. Ask for the missing samples in Phase 0. Do not design for a layout nobody has seen. Keep real samples outside the repository, because they contain personal data.

---

## 1. Role and goal

You are the senior engineer on an existing Laravel 12 / PHP 8.2 school attendance system in `school_attendance/`. Build an import engine that turns MIS documents into reviewed, approved, reversible changes to the system's existing data.

The MIS office will not get accounts, change its document process, or give us database access or schema documentation. So the engine must adapt to the documents, and it must say "I don't know" when a document does not answer a question.

The pipeline is:

```
receive -> store original -> detect format/category -> extract -> map fields -> normalize
        -> match to existing records -> validate/reconcile -> admin review -> approve
        -> apply through existing business rules -> history/versions -> rollback
```

Nothing before "apply" may write to `users`, `subjects`, `sections`, `courses`, `class_schedules`, `schedules` or `enrollments`.

## 2. Rules that always apply

1. **No invented data.** A missing or unreadable value stays empty and is marked `missing` or `uncertain`. No default course, teacher, room, section, term, email or ID. Resolve AM/PM only with the rule in section 6; otherwise flag it.
2. **No teacher assignment from a subject name or subject code alone.** See section 7 for what counts as evidence.
3. **No unrelated changes.** An import may only touch records named in its approved change set. A record that is absent from a file is not a request to delete it.
4. **Reuse first.** Before adding a table, model or service, name the existing one you considered and why it does not fit.
5. **Keep role permissions, routes, UI colors and unrelated modules as they are.** Do not reformat or refactor files outside the task.
6. **Unknown means ask.** Decisions in section 4 belong to the project owner. Record the answer; do not pick silently.
7. **Never report a check as passed unless you ran it.** Show the command and the result.

## 3. What the repository already has

Verify each point in Phase 0 and correct this list if the code has moved on.

### Data model

- Students, teachers, parents and admins are all rows in `users`, separated by `role`. `App\Models\Student` is an unused stub; do not build on it.
- `users.student_number` is nullable and unique in the database. `users.employee_id` is indexed but **not** unique in the database; only the registration form checks it.
- `users.section` is `varchar(20)`, while `sections.name` allows 50 characters.
- `users.email` is nullable, but the current CSV importers require a Gmail address, plus a distinct strong password for each new account.
- `sections` belong to `courses`, which belong to `departments`.
- `subjects` acts as the class offering: one `code`, one `instructor_id`, one `year_level`, one `semester`, one optional `section`. The code is unique through form validation only, not in the database.
- `subjects` and `class_schedules` have a semester or no term at all. Neither has an academic year.
- **No MIS section number or class number exists anywhere** in the schema.
- `ValidStudentId` and the registration page accept only seven digits as a student number. This is correct and must not be loosened. MIS files can contain wrong numbers with a letter (section 3A).
- `attendances` are unique per student, subject (both `subject_id` and `subject_code`) and date, so a class that meets twice in one day shares one attendance record. Sessions and warnings link by `subject_code`.
- `attendances` has an `academic_year_id`; the schedule tables do not.

### Two schedule tables

- `class_schedules` is the section-aware source of truth. `teacher_id` and `section_id` are required columns, and the form also requires a room.
- `schedules` is the older per-subject table. `Admin\ClassScheduleController` mirrors every change into it, and attendance code still falls back to it.
- The write rules live in **private methods** of `Admin\ClassScheduleController`: `ClassScheduleLock::acquire()`, `ValidScheduleSlot`, matching section to subject, one instructor per subject, `assignUnownedSubject`, `syncAttendanceSchedule`, cache flushing and activity logging.

### Rosters

- A student is on a subject's roster if they are in `enrollments` **or** their year, semester, course and section match the subject (`Subject::getAllStudents`, `User::getAllSubjects`).
- So enrollment rows can add a student to a class but cannot take out one who matches by profile.
- **A subject with an empty `section` pulls in every student of that course, year and semester**, and the absence job then marks them absent. An imported class must never be saved that way.
- When a subject has no `class_schedules` rows, student schedules and the absence job use its `schedules` rows, with explicitly enrolled students included.
- Removing an enrollment also revokes student-assistant roles (`Admin\EnrollmentController::destroy`).

### Live effect of schedule writes

- `SchedulePublicationService` only sends notifications and stores one hash per term. It does not hide unpublished schedules and it is not a version history.
- `attendance:mark-absent` runs every 30 minutes and reads `class_schedules` directly. **A wrong imported schedule can mark students absent, and alert their parents, within half an hour.**

### Existing imports

- `AdminController::importStudentsCsv` and `importTeachersCsv` write straight to `users` with no review. New students without a course become `BSCS`; new teachers without a position become `Instructor`. The new engine must not copy those defaults.
- Keep from them: BOM handling, header normalization, conflict checks when email and ID point to different people, refusal to modify accounts with another role, refusal to reactivate deactivated or deleted accounts.

### Pieces to reuse

| Need | Existing piece |
|---|---|
| Excel/CSV reading | `maatwebsite/excel` 3.1 (PhpSpreadsheet 1.30); used only for exports so far |
| Private file storage | `filesystems.private_uploads_disk` and the disk guard in `ExcuseAttachmentStorage` |
| Public form without an account | `guest.excuse` routes: `signed` + `throttle` |
| Bot protection | `bot.protect` middleware (honeypot and Turnstile) |
| On/off switch | `FeatureFlagService` and the `feature:` middleware |
| Audit log | `spatie/laravel-activitylog`, `activity('academic')` |
| Running Python safely from PHP | `FaceMatcherProcess` |
| Spreadsheet formula injection | `App\Traits\SanitizesExport` |
| Day parsing | `AdminController::parseScheduleDays` (private; extract it, do not copy it) |
| Admin access | `auth, admin, admin.ip, admin.2fa, admin.auditor` group; `canMutateAsAdmin()` allows `super_admin` and `data_entry`; auditors are read-only |

### Runtime limits

- Production uses PostgreSQL, tests use in-memory SQLite, and `.env.example` uses MySQL. Migrations and queries must work on all three. SQLite does not prove row locking.
- The queue worker shares the web container by default, with a 90 s timeout, 192 MB of memory and `retry_after` 120. It only listens to the default queue, so a new named queue is never processed unless `docker/start.sh` changes too.
- Web requests stop at 60 s with 256 MB of memory.
- nginx accepts 50 MB, but the nginx/PHP-FPM image sets no `upload_max_filesize`, so PHP's 2 MB default probably applies. The 64 MB setting is only in Apache files. Confirm and fix, since scans will exceed 2 MB.
- The Docker image has Python 3 and OpenCV. It has no Tesseract and no PDF text or PDF-to-image tools.

## 3A. What the real documents show

Based on one COR (Second Semester 2026-2027) and one master list (First Semester 2026-2027). They are from different terms, so they could not be compared with each other. Treat anything marked *likely* as unconfirmed.

### The "teacher masterlist" is really an Enrollment Master List

It is not a list of teachers. **Each file is one class: its details, its teacher and its student roster.**

- Old binary `.xls`, one sheet, made for printing: over 260 merged cells, no simple table at the top.
- Title rows: school, city, `Enrollment Master List`, term and school year.
- Label and value pairs, each in merged cells: `Descriptive Title`, `Time1`, `Day1`, `Room1`, `Section`, `Subject Code`, `Name of Teacher`. The "1" suggests a second meeting time can appear (*likely*).
- The roster heading is split over two rows: `Student No.`, `Student Name`, `Year Level`, `Class Number`, `Course`. The row number has no heading.
- Footer: date and time printed as Excel serial numbers, page number, form number. It says page 2 of 2, so longer lists may repeat headings (*likely*).
- The teacher appears as a title and a name only. **There is no employee ID, email or department.**
- Numbers such as section, year level and student number are stored as text.

### COR

- Header: student number, year level in words ("Fourth Year"), full course name, student name with full middle name, term and school year.
- Class table: row number and section number together in one column ("1 2327"), subject code, class number, units, time, day, room, teacher name.
- **The teacher column is blank** in the sample. There is no subject title, block section, email or employee ID.
- Table lines run through some of the text, which will hurt OCR.
- Units total 14.0 and match the rows, so the total can be used to check the reading. Units do not always equal weekly hours, so do not use hours as a check.
- It also shows payment, scholarship and a signature. **Do not extract or store these as fields.**

### What the fields mean

| MIS field | Meaning | Consequence |
|---|---|---|
| `Section` (4 digits, such as 1404) | One class: one subject, teacher, time and room | **The key that should link a COR row to a master list** (*likely*), together with term and school year. It is not our `sections` table, which holds student blocks such as "A". |
| `Class Number` | The student's own number in that class. In the sample it runs from 1 to 47, once each, for 47 students. | **It does not identify a class. Never match classes with it.** A COR row and the roster row should show the same number (*likely*), which is a useful extra check. |
| Student number | Seven digits: `9999999` (37 of 47). The other 10 look like `99A9999`; the project owner confirmed these are **MIS errors**. | Keep as text and check with `ValidStudentId`. Flag a number with a letter as invalid. Never remove the letter or swap it for a digit, because that could point to another student. |
| Course | "Bachelor of Science in Computer Science" on the COR, "BS Com Sci" on the list, `BSCS` in our app | Needs an alias table that an admin confirms. |
| Subject code | `GE 08CS`, `THS 103`, `WPD`; can contain spaces | Existing app codes may be written differently. Compare without spaces, but let an admin confirm the link. |
| Names | "Surname, Given M." on the list, full middle name on the COR; "Jr." may come before or after a period; one has no initial; "ñ" appears | Never match on a name alone. Names are used to spot conflicts and in the student ID check (section 7). |

### What follows from this

- A full set of master lists for a term should hold nearly everything needed: classes, teachers, schedules and rosters, in exact digital form. CORs add units and full names, and mainly serve as a cross-check.
- So build the master list import first. It delivers most of the value without OCR.

## 4. Decisions for the project owner

Present these at the end of Phase 0 with what you found, a recommendation and the cost of each option. Do not start the phase that depends on a decision until it is answered. Add any new ones you find.

| # | Decision | Why it matters | Needed before |
|---|---|---|---|
| D1 | **How do we store one subject taught to several sections by different teachers?** Options: (a) one `subjects` row per MIS section; (b) allow a teacher per `class_schedules` row and relax the one-instructor rule; (c) a new class-offering table. | Today one subject code has one instructor. An MIS section is also one subject, teacher and schedule, so (a) appears to fit best and change the least. **Recommended: (a)**, with the MIS section number and academic year in new columns, a distinct internal code, the MIS code kept for display, `subjects.section` set to the MIS section number so nobody joins by profile, and the roster taken only from `enrollments`. Check every screen that shows the code, and how the class appears on the admin schedule page, since `class_schedules` requires a student block that MIS does not provide. **This is the biggest risk in the project.** | Phase 1 |
| D2 | Is the master list the full roster of a class, and the COR the full list of a student's subjects? If so, how do we handle students who match a class by profile but whose COR does not list it? | Enrollment rows cannot remove them today. | Phase 3 |
| D3 | Are MIS section numbers unique within a term, and are they used again in later terms? Is `Class Number` really the student's number in the class? | Section number, term and school year together form our key. Ask the registrar to confirm both. | Phase 1 |
| D4 | Should imported schedules carry an academic year? | Only a semester is stored now, so next year's import can collide with this year's. Both documents print the school year, so **yes is recommended**. | Phase 1 |
| D5 | May an import create student, teacher, subject or section records, or only update existing ones? If accounts can be created: which email, and how is the first password delivered? | Neither document has an email address. The recommended default is to list unknown people for an admin and create no accounts. Classes will probably need to be created, after approval. | Phase 3 |
| D6 | **Partly answered:** the correct student number is seven digits, and numbers with a letter are MIS errors. The owner wants the last digits used to find the student; together with the name; see the ID check in section 7. Still open: does the end of a wrong number match the correct one? Check the 10 wrong numbers in the sample against the students' real numbers. | About one in five students in the sample is affected, and they can join a class only when the ID check or an admin identifies them. | Phase 3 |
| D7 | MIS gives only a teacher's name. May an admin confirm once that a printed name means a certain teacher account, and may later imports reuse that link? | Without an employee ID there is no automatic way to identify a teacher safely. | Phase 3 |
| D8 | Which OCR engine: in our container, in a separate worker, or an outside service? | Memory limits against cost, and an outside service would receive student data. | Phase 5 |
| D9 | How long are originals and extracted data kept, and who may open them? The Philippine Data Privacy Act probably applies; confirm with the school's data protection officer. | Personal data; also decides cleanup jobs. | Phase 2 |
| D10 | May the uploader approve their own import? Who may roll back? | Existing roles do not separate these. | Phase 3 |
| D11 | How does MIS receive the submission link, and what happens if it leaks? | Decides link lifetime, passcode and limits. | Phase 6 |
| D12 | When does an approved change take effect mid-term: now, or on a chosen date? | There are no effective dates, and changes are live at once. | Phase 3 |

## 5. Proposed architecture

Treat this as a starting proposal. Phase 0 must confirm it or argue for something simpler.

### Components

Put these under `app/Services/MisImport/`, with thin controllers and queued jobs.

| Component | Job |
|---|---|
| Intake | Validate the file, hash it, store the original privately, record who or which link sent it. Used by both admin upload and the portal. |
| Format detector | Decide by content, not file extension: xlsx, xls, csv, PDF with text, scanned PDF, mixed PDF, JPG, PNG. |
| Category detector | Score likely categories (COR, enrollment master list, teacher list, class schedule, unknown) from headings and columns, and keep the reasons. An admin can change the result. |
| Extractors | One interface, one class per format. Output raw values with their location (sheet and cell, or page and box), method and confidence. |
| Mapping profiles | Saved, versioned rules from source labels to our fields. Editable by admins. Never contain executable code. |
| Normalizer | Trim, unify case, dates, days, times, semesters and section names. Keep the raw value beside the normalized one. |
| Matcher and reconciler | Link rows to existing records and compare documents with each other. Read-only. |
| Change set builder | Produce explicit create, update, enroll and remove proposals with before and after values. |
| Applier and rollback | Write approved changes through shared domain services, and record a journal. |

### Schedule writes

Move the schedule rules out of `Admin\ClassScheduleController` into one service, such as `ClassScheduleWriter`. The controller and the importer both call it. Write tests for the controller's current behavior **before** moving anything, and keep them passing unchanged.

### Database assessment

Deliver a table with one row per need: the need, the existing table considered, reuse / extend / new, and the reason. Expect the staging data to need new tables, because nothing similar exists. Likely candidates:

- documents (original file, hash, source, category, retention date)
- import batches (one processing run of a document or group of documents, and its status)
- staged rows (raw, normalized, confidence, location, match, issues)
- mapping profiles and their versions
- change journal (record, action, before, after, applied/rolled back by and at)
- submission links (hashed token, expiry, limits, revoked at)
- confirmed aliases (teacher name, course name, subject code, wrong student number; who confirmed it and when)

Merge any that Phase 0 shows are not needed. Do not create second copies of students, teachers, subjects, sections, schedules or enrollments. Migrations add only; they do not drop or rename existing columns.

### Batch status

`received -> processing -> needs_mapping -> needs_review -> approved -> applying -> applied -> rolled_back`, plus `failed` and `rejected`. Enforce allowed transitions in one place, on the server.

## 6. Extraction strategy

1. **Prefer exact sources.** Read spreadsheet cells and PDF text directly. Use OCR only on pages with no usable text. Decide per page, since a PDF can mix both.
2. **Spreadsheets:** support `.xls` and `.xlsx`. Find labels and headings by their text, not by cell address. Read label and value pairs as well as tables, and handle merged cells, two-row headings, several sheets, repeated headings and footers. Read stored values only; never evaluate formulas. Keep IDs and section numbers as text.
3. **CSV:** detect delimiter and encoding, including UTF-8 with BOM and Windows-1252, so names with "ñ" survive.
4. **CORs:** treat the student header block and the subject table as separate regions. One subject may have several meeting lines (lecture and lab); if two fall on the same day, flag it, because attendance keeps one record per subject per day. One file may hold many CORs, and one COR may span pages. Check samples for a barcode or QR code, which may be more reliable than OCR.
5. **Times:** MIS prints AM or PM only once, after the end time ("10:00 - 01:00 pm"). Apply it to the end time, then choose the start time that falls before the end and gives the shorter class. So this example is 10:00 AM to 1:00 PM. Flag the row if no suffix is printed or the class would last longer than a configured limit.
6. **COR checks:** split the row number from the section number, and compare the units total with the sum of the rows. A mismatch sends the whole COR to review.
7. **OCR:** correct rotation and skew, keep word-level confidence and position, process one page per job, and cap pages and pixels. OCR sits behind an interface so the engine chosen in D8 can be replaced.
8. **Confidence** is stored per field. Thresholds live in config and are set from measured results on the samples. An ID, section number, day, time or teacher below the threshold always goes to review. A value that matches a valid format is not proof it was read correctly.
9. **Unknown layouts** go to `needs_mapping`. The admin maps the fields next to the original and can save a profile. A saved profile applies only when the document's headings match it; otherwise it goes back to mapping.

## 7. Matching, validation and reconciliation

### Matching people

- Students match on normalized `student_number`. Follow the ID check below. Save each approved result so the same wrong number is recognized next time, and never write the wrong number to `users`. The other students in the file can still go ahead. Teachers match on normalized `employee_id` when a document has one; otherwise only through a name link that an admin has confirmed (D7). Include soft-deleted, inactive and pending accounts in the lookup so they are reported, not duplicated.
- **Student ID check (rule set by the project owner):**

  | Number in the file | Check | Result |
  |---|---|---|
  | Valid, such as `1234567` | Find the exact number in `users` | Found: passed. Found but the name is clearly different: conflict. Not found: report it; never fall back to the last digits. |
  | Has a letter, such as `123A567` | Find student accounts with the same last 3 digits **and** the same name | One account: matched, marked "Matched by last 3 digits + name". None or several: an admin chooses. |

  - A "Matched by last 3 digits + name" row needs no separate click, but review lists these rows together with both numbers and both names, so the admin sees them before approving the batch. Nothing is applied without that approval.
  - Never match on the digits alone, and never on only 2 digits. In the sample class, 23 of 47 students share their last 2 digits with a classmate and 2 share their last 3.
  - Name comparison: MIS prints "Surname, First M."; `users.name` is one field built as "First Middle Surname". Surname and first name must agree. Ignore capitals, periods, extra spaces, the position of "Jr.", and `ñ` typed as `n`. A middle name or initial may be missing, but if both have one and they differ, an admin chooses.
- Apart from that check, an unconfirmed name is only a suggestion for the admin. It is never an automatic match. A confirmed teacher name that later fits two accounts goes back to review.
- Same ID with a clearly different name is a conflict. Two teachers with the same `employee_id` is a conflict. A match to another role is blocked.
- An import never activates, approves, reactivates or changes the role of an account.

### Matching classes and teachers

Use the strongest evidence available and record which rule was used:

1. MIS section number, semester and school year agree, and the subject code agrees too. If the code differs, it is a conflict.
2. Section number missing: subject code, semester, school year, day, time and room all agree, and only one class fits.
3. Anything less is `unresolved`, and an admin decides.

Never use `Class Number` to match a class. Documents from different terms are never compared.

A teacher is proposed only when a master list or similar document names the teacher for that exact class **and** the teacher is identified by employee ID or a confirmed name link. A teacher name on a COR is supporting evidence, not an assignment. A blank teacher on a COR is normal and is not an error.

### Issue types

Every issue has a type, severity, plain explanation, and link to its source location.

| Type | Examples | Effect |
|---|---|---|
| Invalid | student number with a letter or the wrong length | Goes through the student ID check (section 7). If no single account fits, blocks that student only |
| Missing | no student number, no section, room "TBA" | Blocks that change if the target requires the field |
| Duplicate | same file hash, same COR twice, repeated row | Flag; same file is not processed twice by accident |
| Inconsistent | COR time differs from the master list, name differs from ID, student on a COR but not on the class roster | Admin must choose; both values are shown |
| Uncertain | low OCR confidence, missing AM/PM, unknown course name | Admin must confirm |
| Conflict | teacher, room or section double-booked; one-instructor rule broken | Blocks until resolved |

Check double-booking against the **final** schedule after all approved changes. Checking row by row wrongly rejects two classes that swap times or rooms.

### Admin review

- Show the original beside extracted values, with filters by issue type and confidence.
- Show a before/after difference for each change and the number of students affected.
- Allow accept, correct, skip and bulk accept. Bulk accept covers only rows without issues.
- Record who corrected what. Keep the extracted value as well as the correction.
- Approval locks the change set. Any later edit needs a new approval.

### Applying

- Run in a queue job inside a transaction, take `ClassScheduleLock` first, and write through the shared services so the `schedules` mirror, caches and activity log stay correct.
- Compare each record with the "before" value from review. If it has changed since, stop that change and send it back to review.
- Applying the same batch twice must change nothing the second time.
- Before applying, warn if a change affects a class that is in session or due today. Follow D12 for timing.
- Do not send notifications for each row. Admins still use the existing Publish action.
- Removing a schedule or enrollment always needs explicit approval, even when the file claims to be complete.

### Versions and rollback

- Each applied batch is a version with a full journal.
- Rollback restores the "before" values through the same services. If someone changed a record after the import, do not overwrite it; list it for the admin.
- Rollback never deletes or edits attendance, sessions, warnings or corrections. It lists attendance recorded while the version was live, so an admin can decide what to do.

## 8. Security and privacy

- **Files:** check type by content, plus size, page, row, pixel and unzipped-size limits. Reject macros, encrypted files and files with external references. Use generated file names. Store privately, and never on the `public` or Cloudinary disk.
- **Downloads:** go through an authorized controller with `nosniff` and an attachment header. Log each access.
- **External tools:** pass arguments as arrays, never through a shell string. Set time and memory limits, use a temporary folder per job, and always clean it up.
- **Extracted text is untrusted.** Escape it in views, sanitize it in exports, and never treat it as an instruction, including if an AI service is ever used.
- **Submission portal (upload only):**
  - Long random link, stored hashed, with expiry, revocation, upload count limit and optional passcode.
  - `bot.protect`, rate limits, and a total storage limit.
  - Shows a receipt number, and nothing about students, matches or earlier uploads.
  - Uploads wait for an admin and never apply on their own.
  - An invalid, expired or revoked link gives the same response.
- **Roles:** auditors can view but not upload, map, approve, apply or roll back. Check permissions on the server for every action, not only in the menu.
- **Logs:** record batch IDs and counts. No names, IDs, document text or tokens.
- **Outside services:** no document leaves our systems unless D8 and D9 approve it in writing.

## 9. Phases

Do **one phase per session**. Start each one by reading `docs/mis-import/` and end with the report in section 12. Everything stays behind a new `feature.mis_import` flag that is **off by default**.

| Phase | Deliver | Done when |
|---|---|---|
| **0. Investigate** (no code) | `docs/mis-import/00-assessment.md`: checked version of section 3, schema and relationship map, every place that writes or reads schedules and rosters, sample document analysis, database assessment, decisions with recommendations, test baseline | Owner has answered D1, D3 and D4. **Stop and wait.** |
| **1. Foundation** | Tests for current schedule behavior, shared schedule service, changes from D1/D3/D4, feature flag, upload limit fix | Existing tests give the same results as the baseline; the admin schedule page behaves the same |
| **2. Excel/CSV intake** | Admin upload of one or many files, private storage, detection, mapping profiles, staging, history list, Enrollment Master List profile | The sample master list is staged with all 47 students (10 flagged for an invalid student number), its class and its teacher name, and no live table changes |
| **3. Match, apply, roll back** | Matching, name links, issues, review screens, approval, apply, versions, rollback, for master lists | Acceptance items 2 to 7, 9 and 10 pass for master lists |
| **4. Digital PDF and COR checks** | PDF text extraction, COR parsing, comparing CORs with imported classes and rosters | Every field in the sample CORs is either correct or flagged, and differences from the roster are listed |
| **5. Scans and images** | OCR worker, confidence, side-by-side correction, using the same COR parsing | Accuracy per field is measured on real scans and reported |
| **6. Submission portal** | Link management and public upload page | Security tests pass; the owner approves turning it on |
| **7. Finish** | Cleanup jobs, monitoring, full documentation, decision on the old CSV imports | A trial import works on a staging copy with realistic volume |

If D1 requires a large change to attendance or QR code, stop and propose it as its own project first.

## 10. Testing

Write the test first for each behavior. Use synthetic data in committed fixtures; never commit real CORs, names or student numbers.

Cover at least:

- **Extraction:** moved headers, renamed columns, several sheets, leading zeros, "ñ", multi-line classes, multi-COR files, rotated scans, empty and damaged files.
- **Parsing:** `MWF`, `TTH`, `M/TH`, `SAT`, `09:00 - 10:00 am`, `10:00 - 01:00 pm`, `01:00 - 02:30 pm`, noon and midnight, missing AM/PM, "Fourth Year", "1 2327", dates stored as serial numbers.
- **Matching:** student number with a letter (the number itself is never rewritten, the rest of the class still imports), last 3 digits with the right name (matched and marked), last 3 digits with another name (not matched), two accounts that fit (admin chooses), valid number not found (reported, no fallback), "Surname, First M." against "First Middle Surname", same name with different IDs, same ID with different names, duplicate employee IDs, deleted, inactive and pending accounts, wrong role.
- **Teacher rule:** a matching subject name or code alone never assigns a teacher, and neither does an unconfirmed name.
- **Class identity:** the same class number in two sections never links them; the same section number in two terms makes two classes; one subject code with two sections and two teachers imports correctly.
- **Roster:** students of the same course and year who are not on the list do not join the class and are not marked absent.
- **Isolation:** compare every live table before and after. Staging changes none; applying changes only approved records.
- **Applying:** time swap, stale record, repeated job, failure halfway, two admins at once. Test locking on PostgreSQL, not only SQLite.
- **Absences:** after apply and after rollback, `attendance:mark-absent` acts on the right students.
- **Rollback:** full restore, and a record edited after the import.
- **Security:** each role on each route, fake file types, zip bombs, script in cell text, expired and revoked links, rate limits, direct file URLs.

Run and report:

```
php artisan test
vendor/bin/phpstan analyse
vendor/bin/pint --test <changed files>
npm run build
```

Compare with the Phase 0 baseline. Report older failures separately, and do not fix unrelated ones.

### Acceptance criteria

1. An xls, an xlsx, a CSV, a text PDF, a scanned PDF, a JPG and a PNG each reach review with the right format detected.
2. An unknown layout can be mapped by an admin and works on the next similar file with no code change.
3. Every staged value can be traced to its file and location.
4. No missing or uncertain value reaches a live table without an admin's action.
5. No teacher is assigned without the evidence in section 7.
6. After an apply, all records outside the change set are unchanged, and `schedules` agrees with `class_schedules`.
7. Rolling back an untouched batch restores every changed value and leaves attendance as it was.
8. MIS can submit a file without an account and can see nothing else.
9. The original can be downloaded byte for byte, matching its stored hash, until its retention date.
10. With the flag off, the app behaves as it did before.

## 11. Working agreement

- Follow `AGENTS.md`, which is in the folder above the repository. Run git only inside `school_attendance/`.
- `AGENTS.md` says to push finished work to `main`. A push to `main` starts CI and an automatic release. So push only when tests pass, migrations add only, and the flag is off by default.
- Treat these as blocking and ask first: any open decision in section 4, turning the flag on in production, opening the portal, adding a paid or outside service, changing or deleting existing data.
- The working tree may contain someone else's unfinished changes. Stage your own files by path. Never use `git add -A`, reset or stash.
- New screens use the existing admin layout, components and CSS variables. Add no new colors. Show status with text or an icon as well as color. Check at phone width.
- Before adding a package or system tool, state its license, size, memory use and maintenance status.

## 12. Documentation and phase report

Keep these in `docs/mis-import/`:

- `00-assessment.md` and `decisions.md` (question, answer, who, date)
- `architecture.md`: components, tables, batch statuses, how to add a format or category
- `admin-guide.md`: upload, map, review, approve, roll back, in plain language with screenshots
- `mis-submission-guide.md`: one page for MIS staff
- `operations.md`: settings, limits, workers, cleanup, what to do when an import fails

End each phase with: what works now, what you tested with real output, what is not done or not verified, new risks, and decisions needed for the next phase.

**Start with Phase 0. Write no application code. Stop when the assessment and decision list are ready.**
