# MIS imports: guide for administrators

Upload a class list from MIS, check it, then apply it. Classes, schedules and class lists change only when an administrator approves the import. Accounts are never created or changed.

## Turn it on

System settings > Features & notifications > **MIS imports**. It is off by default. The page is then under Academic Management > Classes & Sections > **MIS imports**.

## Upload

1. Choose up to 20 Excel or CSV files, 2 MB each. Use one Enrollment Master List per file.
2. Select **Upload**. Each file is read in the background, usually within a few seconds. One file opens by itself; with several files, open each from the list.
3. If a file still waits after about 20 seconds, select **Read now** in the list, or open it and select **Read it now**.

The list shows the class and teacher of each file. **To do** shows only files that still need you. Search by subject, section, teacher or file name. While you review, **Next file** opens the next one that is ready.

The same file is refused until its first import is discarded or deleted. To use a file again after it was applied, open its import and select **Import again**. PDF files, pictures, files with macros, passwords or links to other files are refused.

## Check what was read

Open the import. The top shows how many students are **Ready**, how many have **No account found** and how many you left out. Students who need you come first; **To check** shows only them. Open **What the file says** to see each value and the cell it came from. Problems have one of these labels:

| Label | Meaning |
|---|---|
| Invalid | A student number that is not seven digits. A number with a letter is never changed. |
| Missing | The file has no value there. |
| Duplicate | The same student number or class number appears twice. |
| Uncertain | The text is not clear, or a line could not be read. |
| Inconsistent | The class meets twice on one day. Attendance keeps one record per day. |
| Conflict | A second class starts in the same sheet. Only the first was read. |

## Check the plan

Under each class you see what would change, now and after. Points under **To settle first** need your decision:

| Point | What to do |
|---|---|
| Teacher not linked | Choose the teacher account. You do this once for each printed name. Similar names are listed first, but nothing is chosen for you. If no name is similar, add the teacher first. If the file says TBA, your choice counts for this import only. |
| Term not in the system | Add it under Academic terms. |
| Mixed year levels | Choose the year level of the class. |
| Time or day not clear | Type what is right, or TBA. A time needs AM, PM or noon (nn), or 24-hour time such as 13:00 - 14:30. |
| Class entered by hand | Link it to the MIS list, or keep both. |
| Double booking | Correct the time or room, or tick that it is right. |

Use **Correct something the file got wrong** for any other class detail, such as a wrong section number.

Each student shows how the account was found:

| Label | Meaning |
|---|---|
| Matched | Same number and same name. |
| Same number, name differs a little | The number is the same, but a first name, middle initial or Jr. differs, or the file has no comma after the surname. "Ma." counts as Maria. The student is added. If it is another person, choose **Leave out**. |
| Matched by last 3 digits + name | The number in the file has a letter. Check these before you apply. |
| Confirmed | An admin chose the account, now or in an earlier import. |
| Not matched | No clear account, or the account is deactivated, deleted or not approved. The student is left out for now. If an account may fit, it is named. Choose it or type the right number. |
| Left out | An admin chose to leave the student out. |

Unmatched students do not stop the import. After you apply, the page lists who is not in the class yet. They join the class by themselves, usually within seconds, when their account is approved, corrected or reactivated and it matches by the rules above. A check every 10 minutes catches the rest. Each student who is added, also when you apply an import, gets a notification with a link to **Classes & Schedule**, unless the student turned notifications off. Select **Import again** only to choose an account yourself or type the right number.

The **Student List** of the class shows who is on the MIS list but not in the class yet, and why. A student you remove there, or leave out in the review, is not added again. To put the student back, use **Add a student by hand**. The newest applied import of a class is its list.

Students who are in the class but not in the file stay. Tick them only if MIS confirmed that the list is complete and the student left.

## Apply and undo

1. Select **Save choices** after any change.
2. Select **Approve and apply**. All of it is written, or nothing. If something changed since you opened the page, you are asked to check again.
3. **Undo import** puts classes, schedules and class lists back. It keeps all attendance and anything someone changed after the import, and lists what it kept. Undo the newest import of a class first, and close open attendance.

## Delete an import

Select **Delete** in the list or on the import page. This removes the import, what was read from it and its saved file, and cannot be undone. No class changes, and linked teacher names stay. The audit log keeps who deleted it.

Imports that were applied stay, also after an undo, because they record what changed in your classes. Use **Discard, keep file** instead if you want to keep the file in the history.

## Unknown layout

If MIS renames its labels, the import shows **Unknown layout**. Select **Choose labels** and pick the text that marks each value. New files with the same labels are then read the same way. If a saved format is wrong, choose the labels again under the same name, or select **Stop using** in the list of formats.

## Who can do what

- Administrators can do everything.
- Auditors can see imports, plans and results. They cannot change anything or download the original.

## Give old classes a term

Classes made before terms existed have no term. They keep running in every semester, so they still mark students absent after you switch the active term.

**Before you switch terms:**

1. Open **Academic Management > Academic terms**. If classes have no term, a notice shows how many. Select **Set terms**.
2. Choose the semester, tick the classes (or **Choose all**), choose the term and select **Change term**.
3. Repeat for the other semesters.

- A class can only move to a term of its own semester. If the class has the wrong semester, edit the class first.
- Classes in a term that is not current stop right away. Attendance already recorded stays.
- To move a class back, choose its term under **Show classes in**, then move it to **No term**.
- Classes from MIS already have a term and are not listed.

**New classes added by hand** get a term by themselves: the current term when the semester matches, or else the next term of that semester. A class for a later semester stays hidden from teachers and students until that term is active. If that term has not been added yet, the class has no term and appears in the notice. If you correct the semester of a class that has a term, its term changes too.
