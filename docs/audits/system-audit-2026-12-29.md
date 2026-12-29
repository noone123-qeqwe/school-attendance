# System audit, 29 December 2026

Scope: every role, page and server action, checked on the development computer with test data.
Live records were not opened or changed. Possible weak spots are described in general terms because this repository is public.

## 1. System overview

- Laravel 12 website, installable web app and Android app. 519 routes, about 70 tables.
- Roles: Admin, Auditor (an admin who can only view), Teacher, Student (some act as student assistant) and Guardian.
- There is no OSAS role.

## 2. Results by role

Every page that opens with a normal link was opened as nine different accounts: none crashed.

| Role | Checked | Result |
|---|---|---|
| Admin | School year, departments, courses, sections, teachers, students, classes, enrolment, excuses, corrections, settings, reports | PASSED |
| Auditor | Every page; every attempt to change something is refused | PASSED |
| Teacher | Classes, attendance sessions, roll call, offline marking, excuses, corrections, announcements, reports | PASSED after fixes |
| Student | Check-in, history, calendar, excuses, corrections, settings | PASSED after fixes |
| Guardian | Linked student's records, excuses, notifications, profile | PASSED after fixes |

About 1,500 actions were tried with the wrong role. All were refused and nobody else's record changed.

## 3. Business rules

| # | Rule | Status |
|---|---|---|
| 1 | Only teachers may take attendance | PARTIALLY: admins can correct marks, and a teacher can let a student assistant show the code |
| 2 | Location centre is the teacher's registered laptop | PARTIALLY: the centre is the teacher's current device, whether or not it is registered; admins can choose a fixed campus point |
| 3 | QR and typed codes change every 15 seconds | PASSED after a fix |
| 4 | Three absences in a row restrict the account | FAILED: only a warning exists |
| 5 | Restricted students go through OSAS | FAILED: not built, no OSAS role |
| 6 | Teachers can mark attendance without internet | PASSED after a fix |
| 7 | Offline marks are kept on the device and sent later | PASSED after a fix |
| 8 | Sending twice makes no duplicates; conflicts are handled | PASSED |
| 9 | Students see only their own information | PASSED |
| 10 | Teachers manage only their own classes | PASSED |

## 4. Feature audit

| Feature | Status | Evidence |
|---|---|---|
| Sign-in, wrong details, unknown account, lockout | PASSED | Requests against a copy of the test database |
| Registration and password reset rules | PASSED | Same; no account created or password changed without a valid code |
| Delivery of emails | NOT TESTED | No email was sent during the audit |
| Admin setup from an empty system | PASSED | `SchoolSetupJourneyTest` |
| QR scan, typed code, wrong or expired code | PASSED | `StudentTeacherFullSimulationTest` and others |
| Location limit and presence checks | PASSED | Automated tests |
| Closing and reopening an account by an admin | PASSED | `SchoolSetupJourneyTest` |
| Warning after three absences | PASSED after a fix | `ConsecutiveAbsencesTest` |
| Excuses, corrections, announcements, in-app notifications | PASSED | Automated tests and ownership checks |
| Reports and exports | PASSED | Opened for each role; large PDFs take 4 to 7 seconds |
| MIS import | PASSED | Automated tests |
| Offline marking in a real browser | PASSED after a fix | 6 students marked offline, 6 correct rows after reconnecting |
| Page layout at phone and laptop size | PASSED | 103 page checks across all roles and signed-out pages; no sideways scrolling, unlabelled fields or script errors |
| Face and fingerprint checks | PARTIALLY | Automated tests only, no real person or sensor |
| Android alerts when leaving the class area | PARTIALLY | Emulator only, no real phone |
| Live screen updates through the update server | PARTIALLY | Its failure is tested; the real connection is not |
| iPhone, Safari and Firefox | NOT TESTED | Not available here |
| Many students checking in at once | NOT TESTED | No load test was run |
| Behaviour of the live database, backup and restore | BLOCKED | Live data was off limits |

## 5. Security

- Fixed: an old, unused address could record a check-in without the class code. It was removed.
- Fixed: a phone number that belongs to someone else's sign-in can no longer be saved to a profile.
- Fixed: asking for a sign-in code gives the same answer for known and unknown accounts in the app interface.
- Passed: forged requests, other people's records, database injection through sign-in, known problems in packages, private files on the live site, security headers.
- By request, the password reset page says when an account does not exist. This also lets a stranger check whether one exists.

## 6. Screens

- Removed settings that changed nothing. Corrected the text of the ones that stayed.
- Named one button for screen readers. No colours were changed.
- Small: guardians who open the privacy or terms page get two main headings.

## 7. Server and database

- One attendance row per student, class and day is enforced by the database.
- If the live update server is down, saving still works and no longer shows an error.
- Class list for teachers: 28 to 9 database requests. Offline class list: 24 to 6.

## 8. Fixes

| Severity | Problem | Cause | Main files | Test |
|---|---|---|---|---|
| Critical | Check-in possible without the code | Old address left open | `routes/web.php`, `AttendanceController` | `StudentBackendHardeningTest` |
| Critical | Offline marking did nothing for teachers | The new teacher layout never loaded it | `teacher-shell.blade.php`, `partials/offline-attendance.blade.php` | `OfflineAttendancePageTest` |
| High | Three-absence warning sent once ever, and skipped when a teacher ended class by hand | Three separate copies of the rule | `ConsecutiveAbsences`, `Attendance` | `ConsecutiveAbsencesTest` |
| High | Someone else's phone number could be saved as a sign-in name | No ownership check | `AccountPhone`, `User` | `AccountPhoneTest` |
| Medium | Student assistant codes lasted longer than 15 seconds | Different default | `config/student_assistants.php`, `AttendanceQrTokenService` | `AssistantQrTimingTest` |
| Medium | Saving an excuse could show an error when it had saved | Live update failure stopped the request | `app/Events` | `LiveUpdateFailureTest` |
| Medium | Settings that changed nothing | Never connected | `admin/settings.blade.php`, `AdminController` | `AdminBackendHardeningTest` |
| Low | Offline marks for an earlier day got today's clock time | Time always filled in | `offline-attendance.js` | Real browser run |
| Low | Code request revealed unknown accounts | Different answers | `OtpApiController` | `AuthOtpAndRbacHardeningTest` |
| Low | One close button had no name for screen readers | Missing label | `layouts/app.blade.php` | Read in the page code |
| Low | Slow class lists | One request per class | `SubjectRosterService` and callers | Before and after counts |

## 9. Remaining

1. Account restriction after three absences and the OSAS step need a decision and must be built.
2. Decide whether the location centre must be a registered laptop, and whether the campus point stays.
3. Decide whether student assistants may keep showing the code.
4. Offline marking works only on a class page that is already open, on a device the teacher signed in to as their own. It is off on shared devices on purpose.
5. The server accepts offline marks for dates long ago.
6. Test on real phones, with real faces and fingerprints, and with many students at once.

## 10. Final numbers

Rules and features together:

| Result | Count |
|---|---|
| PASSED | 18 |
| FAILED | 2 |
| PARTIALLY | 5 |
| NOT TESTED | 3 |
| BLOCKED | 1 |
| Problems fixed | 11 |
| Points remaining (section 9) | 6 |

Automated tests after all fixes: 959 system tests and 345 page tests, 0 failures.
