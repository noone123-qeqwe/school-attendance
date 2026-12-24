# MIS import: Phase 0 assessment

- **Date:** 2026-12-24
- **Code checked:** `main` at `37bcd73a`, plus 26 files with someone's unfinished changes in the working folder
- **Scope:** no application code was changed
- **Decisions:** [decisions.md](decisions.md)

How each finding is marked:

- **Tested** - run against the project's in-memory test database
- **Read** - seen in the code, not run
- **Not verified** - needs a check we could not do here

## 1. Summary

The import is feasible, and one MIS section fits one `subjects` row well. Excel master lists should come first, because they hold the class, teacher, schedule and class list in exact form.

Four things must be handled before any import goes live:

1. **Classes never expire.** Changing the current term does not stop old classes from marking students absent (Tested).
2. **The subject code is the real key of a class** across the app. Two classes with the same code mix up attendance (Tested).
3. **A class without a section takes in every student of the same course, year and semester** (Tested).
4. **Schedule changes are live at once.** "Publish" only sends notifications (Read).

Item 1 is not only an import problem. It can happen today to any student in the `enrollments` table when the term changes.

## 2. Test results that shaped the design

| # | Situation | Result |
|---|---|---|
| 1 | Class with no section, 1 student enrolled, 2 students in that course and year | Class list has **2** students |
| 2 | Class with section `1404` and only `schedules` rows, 1 student enrolled | Class list has **1**. The enrolled student sees the schedule and is marked absent when missing. The other student is not affected. |
| 3 | Current term is second semester; class is first semester; student enrolled | Student is **still marked absent**, and the class still shows in the student's schedule |
| 4 | Two classes with code `WPD`, sections 1404 and 1405; student is in 1405 | Attendance recorded by code is saved under **section 1404** |
| 5 | Class code with a space, `GE 08CS-2327` | Teacher class page opens normally |
| 6 | Teacher edits the schedule of a class that has no `class_schedules` rows | **Allowed.** An imported schedule could be changed without the admin knowing. |

## 3. How the data fits together

```
departments -> courses -> sections (student blocks, such as "A")
                              |
users (student) --enrollments-- subjects --instructor_id-- users (teacher)
        \__ same course, year,     |  \
            semester and section   |   class_schedules (subject + teacher + block; admin page)
            also joins the class   |        | mirrored by the admin page
                                   +---- schedules (subject + day + time + room)

attendances, attendance_sessions, warnings, notifications --> linked by subject CODE
academic_years --> linked to attendances and publications, not to subjects or schedules
```

Database rules (Tested on SQLite):

- Unique: `users.student_number`, `users.email`, `enrollments(user_id, subject_id)`, `attendances(user_id, subject_id, date)` and `attendances(user_id, subject_code, date)`.
- **Not unique in the database:** `subjects.code`, `users.employee_id`, `sections` names. The app checks these only in forms.
- Required: `class_schedules.section_id` and `teacher_id`; `subjects.year_level` and `semester`.

## 4. Who writes and reads schedules and class lists

### Writes

| Code | Writes | Notes |
|---|---|---|
| `Admin\ClassScheduleController` | `class_schedules`, mirrors to `schedules`, may set the subject's teacher | Holds all the schedule rules in private methods |
| `AdminController::storeSubject`, `updateSubject`, `destroySubject` | `subjects`, `schedules` | Deletes and recreates `schedules`; one time range for all days; drops the room |
| `TeacherController::storeSubject`, `updateSubject`, `destroySubject` | `subjects`, `schedules` | Teachers can create, edit and delete their own classes |
| `Admin\EnrollmentController` | `enrollments` | Removing a student also ends their assistant role |
| `enrollments:backfill` command | `enrollments` | Adds every student who matches by profile. **Never run it over imported classes without a section.** |
| Seeders | all | Development only |

There are two different day parsers, in `AdminController` and `TeacherController`. The import needs one shared version.

### Reads

| Area | Files | Uses |
|---|---|---|
| Absences | `MarkAbsentStudents`, `AttendanceAutoCloseService`, `CalculateMissedAttendanceAction` | Both schedule tables, class lists. The first one has no term filter. |
| QR and attendance | `QrAttendanceController`, `QrSessionService`, `RecordQrAttendanceAction`, `AttendanceController`, `OfflineAttendanceController`, `AttendanceSessionPolicy`, `PeerBiometricAttendanceService` | `schedules`, subject code |
| Student and parent pages | `StudentScheduleService`, `StudentHomeService`, `HomeController`, `ParentController`, `CalendarService` | `class_schedules` first, then `schedules` |
| Teacher pages | `TeacherDashboardService`, `TeacherController`, `SidebarComposer` | `schedules`, lists keyed by subject code |
| Admin and reports | `AnalyticsService`, `SchedulePublicationService` | Both schedule tables |
| Admin and reports | `AttendanceReportService` | Class lists |
| Conflict check | `ValidScheduleSlot` | `class_schedules` **only** |

33 places look up a class by its code directly. 25 of them do not also check the teacher.

Only `SchedulePublicationService` compares a subject's semester with the current term. Nothing compares the school year. The current semester is also saved in `settings`, in two different forms (`1` and `1st Semester`), so the import must read it from `academic_years`.

## 5. The two MIS documents

Section 3A of [the implementation prompt](../prompts/mis-import-engine.md) describes every field. The main points:

| | Enrollment Master List (`.xls`) | COR (paper scan) |
|---|---|---|
| Covers | One class, all its students | One student, all their classes |
| Term in the sample | First Semester 2026-2027 | Second Semester 2026-2027 |
| Class key | Section number | Section number |
| Teacher | Name only | Blank |
| Subject title | Yes | No |
| Units | No | Yes |
| Quality | Exact text | Needs OCR; table lines cross some text |

Checks on the master list sample:

- 47 students, 47 different student numbers, class numbers 1 to 47 used once each.
- 37 numbers are seven digits; 10 have a letter and are MIS errors.
- 23 students share their last 2 digits with a classmate; 2 share their last 3.

**Not verified:** that a COR section number equals the master list section number for the same class. The samples are from different terms.

## 6. Recommended design

### Storing a class (decision D1, option A)

| MIS value | Stored in |
|---|---|
| Section 1404 | `subjects.section = '1404'`, and a new `subjects.mis_section_no` |
| Subject code WPD | A new `subjects.mis_subject_code`; `subjects.code` becomes `WPD-1404` |
| Descriptive title | `subjects.name` |
| Term and school year | `subjects.semester`, and a new optional `subjects.academic_year_id` |
| Teacher | `subjects.instructor_id`, after the name link is confirmed |
| Time, day, room | `schedules` rows, one per day |
| Students | `enrollments` rows |

Why `schedules` and not `class_schedules`: the second needs a student block, which MIS does not give, and we must not invent one. Test 2 shows that student schedules and absences work with `schedules` alone.

A possible alternative is to create a `sections` row called "1404" for each class. We advise against it, because those rows would mix with real student blocks in every admin section list, including the one used to add students.

This choice left four gaps, which Phase 1 closed (see section 11):

1. The admin schedule page and the class count on the academic overview use only `class_schedules`, so they would leave out imported classes.
2. `ValidScheduleSlot` would not see conflicts with imported classes.
3. Teachers could edit imported schedules (test 6, decision D15).
4. Old classes would keep running after the term ends (test 3, decision D4).

### Database assessment

| Need | Existing table considered | Choice | Reason |
|---|---|---|---|
| Students, teachers | `users` | Reuse | Import matches people; it does not create accounts |
| Classes | `subjects` | Extend: 3 optional columns | One row already means one class |
| Meeting times | `schedules` | Reuse | See above |
| Class lists | `enrollments` | Reuse | Already used by absences and QR |
| Terms | `academic_years` | Reuse | Uses the same `2026-2027` style; MIS adds spaces |
| Student blocks | `sections` | Leave alone | Different meaning from an MIS section |
| Original files | `subject_materials`, `excuse_submissions` | **New** `mis_documents` | Those belong to a class or an excuse, and materials are on the public disk |
| Import runs and status | none | **New** `mis_import_batches` | No similar table |
| Extracted rows, issues and matches | none | **New** `mis_import_rows` | Must stay apart from live data |
| Field mapping | `settings` | **New** `mis_mapping_profiles` | Needs versions and history |
| Confirmed teacher names, course names, wrong student numbers | none | **New** `mis_aliases` | One table with a type column |
| Versions and rollback | `activity_log`, `schedule_publications` | **New** `mis_import_changes` | The activity log is deleted after about a year and does not hold full before and after values; publications keep one row per term |
| MIS upload links | signed URLs | **New** `mis_submission_links` (Phase 6) | A signed URL cannot be cancelled on its own |

### Rules the code showed we need

- **Enrollment dates matter.** Absences count only after `enrollments.created_at`. The journal must save that date, and rollback must restore it.
- **Do not change `users.section`, course or year level.** They decide which older classes a student joins.
- **Check conflicts in both schedule tables,** using the final result of the whole import.
- **A class that meets twice in one day** has one attendance record per student for that day. Flag it in review.
- **Teacher and student caches** must be cleared through the same methods the current controllers use.

## 7. Server limits

| Item | Finding | Action |
|---|---|---|
| Upload size | The nginx/PHP image sets no `upload_max_filesize`, so PHP's 2 MB default probably applies. **Not verified** on the live server. | Set it in `docker/php-production.ini`. The sample master list is only 43 KB, so this matters mainly for scans. |
| Queue worker | Shares the web container by default; 90 s and 192 MB per job; default queue only | Enough for Excel. OCR needs its own worker (D8). |
| PDF and OCR tools | Not in the image | Not needed before Phase 4 |
| `.xls` reading | The installed PhpSpreadsheet 1.30 read the sample correctly (Tested) | No new package for Phase 2 |
| Backups | Database backups cover all tables | Extracted student data will be in backups too; include this in D9 |

## 8. Changes to the plan

1. **Phase 1 grows:** add terms to classes, make the absence job respect them, and lock imported classes from teacher edits.
2. **Phase 1 does not need its own project.** Option A avoids changing attendance and QR code.
3. **Phase 4 may shrink** if MIS never sends digital PDFs (D16).

Suggested Phase 1 order:

1. Tests that record how schedules and absences work today
2. Shared schedule service and one day parser
3. Optional term and MIS columns on `subjects`
4. Term check in the absence job, student schedules and teacher lists
5. Admin schedule page and conflict check include `schedules`-only classes
6. `feature.mis_import` switch, off by default

## 9. Risks

| Risk | Effect | Response |
|---|---|---|
| Old classes keep running after a term change | False absences and parent alerts | D4, step 4 above, before any import is applied |
| Section numbers are reused | Two classes merge | Key includes the term; confirm D3 |
| Wrong teacher linked to a name | Teacher sees the wrong class | Admin confirms each name once (D7) |
| Importing next term's lists early | Students marked absent before classes start | Term check; warn when the term is not the current one |
| Same class already entered by hand | Student has the class twice and gets two absences | Duplicate check (D13) |
| Student data in files and backups | Privacy problem | Private storage, retention and access rules (D9) |

## 10. Test baseline

Run on 2026-12-24 on the working folder, including the unfinished changes already there.

| Check | Result |
|---|---|
| PHP tests | 455 tests: **454 pass, 1 fails** |
| JavaScript tests | 260 tests, all pass |
| Static analysis (`phpstan`, level 5) | **238 existing messages.** Compare later runs with this number; new code should add none. |
| Web build | Passes (built to a temporary folder) |
| Python face tests | Not run; Python is not installed on this computer |
| PostgreSQL | Not run. Tests use SQLite, so row locks are not proven. |

**The failing test:** `UnifiedPortalSidebarTest::test_settings_sidebars_and_admin_rbac_permissions_remain_consistent_and_enforced`. It expects the label "Settings" in the settings sidebar. An unfinished change in `resources/views/layouts/sidebars/settings.blade.php` removes that label. It also fails when run alone. It has nothing to do with the import and was left as it is.

The PHP tests ran in five parallel groups, each with its own `TEST_TOKEN` and compiled view folder. That took about 2.5 minutes while the other checks were running.

## 11. What Phase 1 built

Sections 1 to 10 describe the code before Phase 1.

- **Classes can belong to a term.** `subjects` has three new optional columns: `academic_year_id`, `mis_section_no` and `mis_subject_code`. A section number can be used once per term.
- **A class with a term stops when the term does.** It marks absences only while its term is current and only between the term's start and end dates. It leaves student schedules, the teacher dashboard and the teacher class list, and attendance cannot be started for it. Teacher record and report pages still include it.
- **A class without a term works as before.** All classes that existed before Phase 1 have no term, so they still do not stop when the term changes.
- **Imported classes take students only from `enrollments`.** A matching profile never adds a student.
- **Imported classes are protected.** Teachers cannot edit or delete them. Admins can change the title, teacher, units, course and year level, but not the code, semester, section or meeting times.
- **Admins can see them.** The class schedule page has a "Classes from MIS" table, shown only when such classes exist.
- **Conflict checks include them.** A new schedule cannot use a teacher or room already taken by a class that belongs to the same term.
- **One day parser** (`App\Support\ScheduleDays`) replaces the two old ones. The admin form no longer reads "Tues" as Tuesday and Saturday.
- **`feature.mis_import`** exists and is off. It has no switch on the settings page yet, because there is nothing to turn on before Phase 2. Until the switch is added, saving that page keeps it off. Every administrator can open that page.
- **Upload limit:** PHP now accepts 20 MB per file and 50 MB per request.

Left for later phases:

- Deleting an imported class keeps its section number reserved for that term. The importer must restore the deleted class instead of creating a new one.
- If MIS reuses section numbers in later terms, the class code (`WPD-1404`) also needs the term in it, because codes must be unique across all terms.
