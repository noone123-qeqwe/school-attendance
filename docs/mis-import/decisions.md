# MIS import: decisions

Reasons and evidence are in [00-assessment.md](00-assessment.md). Fill in **Answer** and **Date**. Phases 1 to 3 are built.

## Already decided

| Topic | Decision | By | Date |
|---|---|---|---|
| Student number format | Seven digits. Numbers with a letter in MIS files are MIS errors. The registration rule stays as it is. | Project owner | 2026-12-24 |
| Valid number (`1234567`) | Must match exactly. If it is not found, or the name is clearly different, report it. | Project owner | 2026-12-24 |
| Number with a letter (`123A567`) | Match by the last 3 digits **and** the name. One student fits: matched and shown in review. None or several: an admin chooses. | Project owner | 2026-12-24 |
| No super admin | The `super_admin` role is gone from the whole app. Every administrator has the same full access, including the import. Auditors can only view. | Project owner | 2026-12-24 |
| Students who register later | They join the class of their applied MIS list automatically, once an administrator approved the account. Same matching rules as an import. Chosen while building: a student an admin left out or removed stays out. | Project owner | 2026-12-25 |

## Answered for Phase 1

### D1. How do we store one subject taught to several sections by different teachers?

| Option | What changes | Cost |
|---|---|---|
| **A. One `subjects` row per MIS section (recommended)** | Each class gets its own code, such as `WPD-1404`. Its section is set to `1404`, and its students come only from the class list. | Small. Teachers and students see `WPD-1404` instead of `WPD`. The admin schedule page must learn to show these classes. |
| B. Several teachers under one subject code | The one-instructor rule goes away, and every lookup by code changes. | Very large. 33 places look up a class by its code. A test showed attendance being saved under the wrong section. |
| C. A new table for class offerings | Attendance, QR, warnings and rosters move to it. | Largest. This is a separate project. |

**Answer:** Option A.
**Date:** 2026-12-24

### D3. Is the MIS section number a safe key? (ask the registrar)

1. Is a section number used only once within a semester?
2. Is it used again in a later semester or school year?
3. Is `Class Number` the student's own number in the class?

**Recommended until confirmed:** identify a class by section number + semester + school year. That stays correct if numbers are reused in a later term. If they are, the class code also needs the term in it.

**Answer:** Use section number + semester + school year for now. The three questions to the registrar are still open.
**Date:** 2026-12-24

### D4. Should each imported class belong to one school year and semester, and stop when that term ends?

**Recommended: yes.** Today, changing the current term does not switch off old classes. In a test, a student in a first-semester class was still marked absent while second semester was the current term. Imported class lists would make this happen at scale.

This adds an optional term to `subjects`. Classes without a term keep working as they do now. It changes the absence job, student schedules and teacher class lists.

**Answer:** Yes.
**Date:** 2026-12-24

## Answered for Phase 3

On 2026-12-24 the project owner chose the recommended answer for every question below, except D6, which still needs a check by hand.

| # | Question | Recommended | Answer / date |
|---|---|---|---|
| D2 | Is a master list the complete list of students in that class? When a newer list no longer has a student, should we remove them? | Treat it as complete only if the registrar confirms. Show missing students as proposed removals that an admin must approve. | As recommended, 2026-12-24 |
| D5 | May an import create classes? May it create student or teacher accounts? | Classes: yes, after approval. Accounts: no. MIS gives no email address, so list the unknown people for an admin. | As recommended, 2026-12-24 |
| D6 | Do the last 3 digits of the 10 wrong student numbers match the students' real numbers? | Check a few by hand first. If they do not match, those students will always need an admin. | Still open. The rule stays: last 3 digits + name. |
| D7 | May an admin link a printed teacher name to an account once, and may later imports reuse the link? | Yes. Without it, every import needs every teacher chosen again. | As recommended, 2026-12-24 |
| D10 | May the person who uploads also approve? Who may roll back? | Any admin who can make changes may upload, approve and roll back, including their own uploads. Every step is logged with the admin's name. Auditors can only view. | As recommended, 2026-12-24 |
| D12 | When does an approved change start? | At once by default, with a warning if the class meets today. No scheduled start dates in the first version. | As recommended, 2026-12-24 |
| D13 | What happens to classes already in the system for the same term? | Never replace them automatically. Show possible duplicates and let an admin link or keep them. | As recommended, 2026-12-24 |
| D14 | Our app needs one year level per class. What if the class list has mixed year levels? | Use the year level when all students share it. Otherwise an admin chooses. | As recommended, 2026-12-24 |
| D15 | May teachers still edit or delete an imported class? They can today. | No for schedule, section, code and deletion. Yes for materials, announcements and attendance. | As recommended, 2026-12-24. Built in Phase 1. |

## Needed later

| # | Question | Recommended | Before | Answer / date |
|---|---|---|---|---|
| D9 | How long do we keep uploaded files and extracted data, and who may open them? Confirm with the data protection officer. | Files: until the end of the next semester. Access: admins who can make changes. | Phase 2 | No `super_admin` step (2026-12-24). How long to keep files is still open. Phase 2 saves the recommended date with each file and deletes nothing. |
| D16 | Will MIS ever send digital PDFs, or only paper CORs and Excel files? | If only paper, skip PDF text reading and go straight to scans. | Phase 4 | |
| D8 | Where does OCR run? | Decide after a trial on real scans. Start with Tesseract in its own worker, so it cannot slow down attendance. Avoid outside services, because they would receive student data. | Phase 5 | |
| D11 | How does MIS get the upload link, and how long does it last? | One link per semester with a passcode sent separately. An admin can cancel it at any time. | Phase 6 | |

## Samples still needed

- A COR and a master list from the **same semester**, for the same class
- A class that meets at two different times (`Time2`, `Day2`, `Room2`)
- A master list longer than one printed page
- A class with students from different programs or year levels
- Three or more CORs from other programs, including an irregular student
