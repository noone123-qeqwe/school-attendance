# Performance and scalability, 29 December 2026

Measured on a development computer (8 GB memory, shared with other programs) with a practice school:
2,000 students, 80 teachers, 300 classes, 12,000 enrolments, 302,000 attendance records.
The live server got only a few ordinary page visits. Its database was not opened.

**Read the numbers with this in mind.** MySQL 9.7 stood in for the live TiDB database, and eight local PHP processes stood in for
the live server's eight. Times on the live server will differ. "Before" is version 9.1.307, or 9.1.306 where stated.
Differences under about 100 ms between two page timings can be chance.

## Status

| Work | Status |
|---|---|
| Faster school-wide lists and counts, index changes | Implemented and verified locally; not yet on the live database |
| Classes that start at the same moment no longer refuse each other | Implemented and verified |
| Long PDF reports in the background | Implemented and verified locally |
| Faster Excel download | Implemented and verified |
| Live attendance list waits for a busy server and honours its pause request | Implemented and verified by tests |
| Alerts marked as read at once, and put back on failure | Implemented; the pages were not clicked through for every role |
| Fewer alert checks while the live connection is up | Implemented; not yet verified with a live connection |
| Smaller logo, photos loaded when scrolled to, lighter parents page | Implemented and verified |
| Styles and scripts compressed during the build | Implemented; not yet verified, needs one server build |
| Keep-awake visit to the public address | Implemented; not yet verified, only the live server can show it |
| Log of slow pages and queries, task delay in the health check | Implemented; the slow-query log was seen working |
| Bulk email, announcements and CSV/Excel in the background | Not implemented: email and announcements already use background tasks, and the downloads finish in time |
| Redis | Not implemented: no benefit with one server (section 4) |
| More than one web server | Blocked by infrastructure (section 10) |

## 1. Initial assessment

The code was already in good shape: at most 25 queries per page, no runaway query loops, lists split into pages, sessions and tasks
in the database, uploads in cloud storage. Median page time was 221 ms. The problems were concentrated in a few places.

## 2. Bottlenecks found

1. The free live server sleeps after 15 quiet minutes. The first visit then took 41 s, and timed tasks stop while it sleeps.
   The old keep-awake visit went to the server's own inside address, which does not count.
2. Admin attendance read all 302,000 records to show one page: 7.3 s.
3. PDF reports over roughly 700 rows ran out of memory or time and failed.
4. When several classes started at once, the database sometimes cancelled one and the teacher saw an error.
5. The live attendance list cancelled its own request every 4 s, so on a slow server it might never update.
6. Processor time is the limit under heavy use, not the database.

## 3. Database

- New index on attendance (date, subject, student, status, excused, deleted). Six indexes that others already cover were removed, so saving a check-in updates fewer.
- School-wide counts leave out non-students without joining the users table. A test checks that the totals stay equal.
- Page query of the admin list: 3.77 s to 0.007 s. Count: 3.33 s to 0.45 s. Thirty-day counts: 1.3 s to 0.44 s.
- Starting a class, renewing its code and saving a check-in are tried again when the database cancels them.

## 4. Caching

- Added: activity log totals, at most one minute old. The log itself is always read fresh.
- Never cached: attendance marks, open classes, codes, sign-in decisions, device and location checks.
- Redis was considered. With one server the existing file cache is as good and costs nothing. A shared cache becomes necessary with a second server.

## 5. Background tasks

- PDF reports over 200 rows are made on a separate queue, so attendance alerts never wait for them. A page shows the progress and starts the download.
  Only the person who asked can open the file. Asking twice gives one report, a failure is shown, and files are deleted after a day.

| Report | Before | After |
|---|---|---|
| Students, 2,000 rows | failed after 30 s | ready 48 s after starting |
| Attendance, 2,000 rows | failed after 30 s | ready 59 s after starting |
| Attendance report, 5,000 rows | failed after 30 s | ready 1 min 56 s after starting |
| Teacher attendance, 2,000 rows | failed, out of memory | same method; this one was not timed |
| Memory for 500 rows | 187 MB | 73 MB |

A weaker live processor will take longer. The reports have up to 15 minutes. Starting can take up to a minute more.

- 200 waiting check-in alerts were worked off in 8.5 s, with no failed task.

## 6. Pages in the browser

- Logo in page headers: 366 KB to 26 KB.
- Parents page: 628 KB to 330 KB, because the student list is sent once instead of twice.
- Photos in long lists load only when scrolled to.
- Styles and scripts: 3.1 MB, 0.65 MB compressed. They are now compressed once during the build instead of on each visit.

## 7. Requests

- The live list never cancels a running request for a routine update, pauses for as long as a busy server asks (at most 60 s), and otherwise waits 8, 16, then 30 s after repeated failures.
- Bell checks drop from every minute to every fifth minute while the live connection is up.
- Limits, sign-in and permission checks are unchanged.

## 8. Attendance

- One at a time, after the changes (median): start a class 158 ms, new code 55 ms, check-in 134 ms, live list 66 ms.
- Eight classes started at the same moment, six times: 48 of 48 started.
- The same check-in sent eight times at once, for 12 students: exactly one record each.
- A check-in is still shown as saved only after the server saved it. The schedule, location, device, 15-second code and offline rules were not changed.

## 9. Load test

Own test program (k6 and Locust are not installed): students opening pages and checking in, teachers starting classes, renewing codes and watching the list, one admin.

| People at once | | Requests/s | Average | Median | 95% under | 99% under | Failed | Check-ins saved once |
|---|---|---|---|---|---|---|---|---|
| 41 | before | 13 | 294 ms | 208 ms | 547 ms | 2.3 s | 0 | 40 of 40 |
| 123 | before | 24.9 | 2.6 s | 3.0 s | 4.3 s | 4.5 s | 0 | 120 of 120 |
| 123 | after | 25.4 | 2.4 s | 2.5 s | 4.3 s | 4.6 s | 0 | 120 of 120 |
| 205 | before | 33 | 5.0 s | 5.5 s | 7.8 s | 8.0 s | 2 class starts | 120 of 200 |
| 205 | after | 33.2 | 5.4 s | 6.2 s | 8.1 s | 8.2 s | 0 | 200 of 200 |

**Speed under heavy load did not improve.** Between 41 and 123 people the processor reaches 100% and pages slow down to seconds.
What improved is reliability: before, two of five classes could not start, so 80 students could not check in.
The test program and the database ran on the same computer, so the server alone would manage somewhat more.
The eight PHP processes used about 470 MB. Database processor time was not captured.

## 10. More than one server

Ready: sessions, tasks and uploads are shared; separate web, worker and scheduler roles exist; health address `/up`; timed tasks run on one server only.
Not ready: the cache, including limits and sign-out marks, is a file on one server; the face matcher runs inside each server; logs stay on each server. A shared cache comes first.
Nothing was moved or bought.

## 11. Infrastructure

- An always-on paid server would remove the 41 s wake-up for certain and give more processor time. This is the most useful step for speed under load.
- No Redis, second server or new service is needed at the present size.

## 12. Files changed

- Database: two migrations (`tune_attendance_indexes`, `create_report_files_table`)
- Reports: `PdfReport`, `BuildReportFile`, `ReportFile`, `ReportFileController`, `report-file.blade.php`, `AttendanceReportService`
- Attendance: `QrSessionService`, `RecordQrAttendanceAction`, `StudentScheduleService`, `AttendanceOpenAlert`
- Admin and teacher: `AdminController`, `TeacherController`, `AnalyticsService`, `Attendance`, activity log, school years, health check
- Browser: `live-attendance-monitor.js`, the student, teacher and admin scripts, notification, parents and list pages, page headers, `sw.js`
- Server: `Dockerfile`, `nginx.conf`, `docker/start.sh`, `config/logging.php`, `SlowWorkLog`, `routes/console.php`

## 13. Remaining

- Check on the live server after release: the index change, wake-up times, compressed files, one long report.
- The student list (607 KB) and the teacher's student list (643 KB) are still large. They show 100 rows per page.
- Excel with 5,000 rows took 15.6 s with other downloads running, measured before its fix. The fix cut its database part from 6.6 s to 1.2 s.
- The student home page takes about 100 ms of processor time, spread evenly, with no single part worth cutting.

## 14. Before and after

| Page (302,000 records) | Before | After |
|---|---|---|
| Admin attendance | 7,332 ms | 994 ms |
| Admin attendance, by student | 5,437 ms | 652 ms |
| Academic overview | 1,576 ms | 686 ms |
| Parents | 1,007 ms | 378 ms |
| School years | 882 ms | 304 ms |
| Teacher dashboard | 768 ms | 507 ms |
| Activity log | 721 ms | 131 ms |
| Admin dashboard | 499 ms | 248 ms |
| Median of 51 pages | 221 ms | 182 ms |
| 95% of pages under | 1,576 ms | 652 ms |

Tests on the final version (9.1.308 plus these changes): 1,006 server tests and 351 page tests pass.

A second read-through fixed four small mistakes in the new report feature: a long queue could have started a second worker on the same report,
files of a removed account or after a storage error would have stayed, and the loading bar kept running after a teacher PDF download.
