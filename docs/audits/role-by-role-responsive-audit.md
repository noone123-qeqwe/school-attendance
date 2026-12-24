# Role-by-role responsive UI audit

Every page and dialog was opened in Chrome with test accounts on a private copy of the
database, at 1920x1080, 1440x900, 1366x768, 1024x768, 768x1024, 430x932, 390x844 and 360x800.
A script measured overflow, cut-off text, tap-target size, contrast, headings and unnamed
controls; screenshots were then looked at.

Statuses: Not Started, In Progress, Issues Found, Improvements Implemented, Verified, Blocked.

| Role | Desktop | Tablet | Phone | Dialogs | Tests | Status |
|---|---|---|---|---|---|---|
| Admin | Pass | Pass | Pass | Pass | Pass | Verified |
| Auditor (view-only admin) | Pass | Pass | Pass | Pass | Pass | Verified |
| Teacher | Pass | Pass | Pass | Pass | Pass | Verified |
| Student and student assistant | Pass | Pass | Pass | Pass | Pass | Verified |
| Parent / Guardian | | | | | | Not Started |
| Sign-in and public pages | | | | | | Not Started |

No role colors, permissions, routes, database structure or business rules were changed.
No major visual redesign was needed, so Superdesign was not used: every fix stays inside the
existing design.

## Admin

Pages: dashboard, academic, students, teachers, subjects, class schedules, sections, terms,
departments, courses, MIS imports, attendance, excuses, corrections, warnings, live QR, GPS,
calendar, announcements, parents, audit log, reports, notifications, enrollment, student
assistants, profile, settings, administrators, roles, policies, system update, health, backups,
and the create, edit and detail pages.

| Severity | Issue | Fix |
|---|---|---|
| Must | Calendar and role dialogs opened inside the scrolled page, so Save could not be reached on laptops and tablets | Page fade-in no longer leaves a transform behind; dialogs fit the screen and scroll inside |
| Must | The "show password" button toggled twice, so it never worked | Second event is ignored; test added |
| Must | Tables pushed their last columns off screen on tablets | Rows become cards up to 1099px |
| Must | "Choose File" was white on white | Uses the portal's button color |
| Should | Term and warning dialogs were wider than the phone | Fields fit the dialog |
| Should | Small tap targets, and form fields that made phones zoom in | 40 to 44px targets on touch screens, 16px fields on phones |
| Should | Missing page headings, labels and dialog names | Added |

## Auditor

Same pages, view-only. Restricted pages return 403 and no write button is shown. The
"Announce" label in the phone bar sat slightly low; fixed.

## Teacher

Pages: dashboard, my classes, class page (overview, students, records, sessions), assistant
submissions, live QR and projector view, calendar, excuse reviews, corrections, absent report,
my excuses, reports, student record and detail, subject students, add and edit subject,
notifications, settings. An account with no classes was checked too.

| Severity | Issue | Fix |
|---|---|---|
| Must | Approve, Reject, Warn and other actions were cut off the right side of tables on tablets | Rows become cards up to 1099px |
| Must | "Clear" filter cut off and filters only 62px wide on tablets | Filters wrap into two columns |
| Must | Page count under class records was almost invisible | Readable text color |
| Should | Buttons, pills and close buttons under 40px on touch screens | At least 40px |
| Should | Phones zoomed in when searching classes or live check-ins | 16px fields |
| Should | Class names, schedules and card labels cut off with "..." | They wrap |
| Should | Empty tables pushed their message off screen | Heading row is hidden when there are no rows |
| Should | Dialog fields were half width; dialogs, notes and checkboxes had no name for screen readers | Full width; names added |

## Student and student assistant

Pages: dashboard, classes and schedule, attendance and calendar, excuses and both excuse forms,
notifications, profile, settings tabs, face and fingerprint setup, scanner, assigned classes and
the assistant's live session. A student with no classes was checked too.

| Severity | Issue | Fix |
|---|---|---|
| Must | Closing the search box or the course panel threw an error, so keyboard focus was lost | Focus returns to the control that opened it |
| Should | Day filters were squeezed beside the search box on tablets | Each gets its own row |
| Should | Notification text squeezed beside its buttons on phones | Buttons move below the text |
| Should | Buttons, filters and calendar arrows 29 to 36px on touch screens | At least 40px |
| Should | Phones zoomed in on the assistant's search and report fields | 16px fields |
| Should | "Outside classroom range" ignored the keyboard | Takes focus and closes with Esc |
| Nice | Page title cut off by the search box at 768px; two equal main buttons in Authorized devices | Search shrinks to an icon; Close is secondary |
