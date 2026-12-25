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
| Parent / Guardian | Pass | Pass | Pass | Pass | Pass | Verified |
| Sign-in and public pages | Pass | Pass | Pass | Pass | Pass | Verified, see limits |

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

## Parent / Guardian

Pages: family overview, attendance and calendar, records, warnings, schedule, excuses and excuse
forms, alerts, my children, account settings (all tabs). A parent with no linked child was
checked too.

| Severity | Issue | Fix |
|---|---|---|
| Must | My Children ran off the right side of phones, cutting off "Unlink" | Cards fit the screen |
| Must | The "All Children" filter ran off the screen on phones | Fits, and shares its row |
| Should | Page fade-in could trap a dialog inside the page (same cause as Admin) | No transform is left behind |
| Should | Filters, links and "Mark read" 17 to 38px on touch screens | At least 40px to tap |
| Should | Room and "In progress" text hard to read on the current class | Stronger contrast |
| Nice | Long child names cut off; search box had no name for screen readers | Names wrap; label added |

## Sign-in and public pages

Pages: intro, sign in, register (steps 1 and 2 for students), forgot password, code entry, new password, admin
two-factor, new-device authorization (first step), forced password change, registration review,
guest excuse form, scan result, privacy, terms, 403 and 404.

| Severity | Issue | Fix |
|---|---|---|
| Must | Guest excuse form cut off the class, date and teacher on phones and tablets | Text wraps, boxes fit |
| Must | New-device page was wider than the phone, cutting off "Cancel" | Fits the screen |
| Should | Phones zoomed in on the password recovery field | 16px field |
| Should | Sign in, privacy and recovery links under 40px on touch screens | Larger tap area |

## Limits

- Live camera, fingerprint, GPS and real email delivery were not tested; they need real devices.
  Their pages, permission messages and forms were.
- Registration step 3 (email code) was not opened, because it would create an account.
- PDF reports were not reviewed.
- Sizes were emulated in desktop Chrome, not on physical phones or in Safari.
- On a local developer copy only, the admin two-factor page shows a scrambled test code.

## Left as they are

- Long event names in the desktop calendar end with "...". The full name opens on click.
- The intro title is light on a light animation for a moment.
- "Register here" on the sign-in page is 30px tall, inside a line of text.
