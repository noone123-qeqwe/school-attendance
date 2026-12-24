# MIS imports: guide for administrators

Phase 2 reads files and shows what they say. It does not change classes, schedules, class lists or accounts.

## Turn it on

System settings > Features & notifications > **MIS imports**. It is off by default. The page is then under Academic Management > Classes & Sections > **MIS imports**.

## Upload

1. Choose up to 20 Excel or CSV files, 2 MB each. Use one Enrollment Master List per file.
2. Select **Upload**. Each file is read in the background, usually within a few seconds.

The same file is refused until its first import is discarded. PDF files, pictures, files with macros, passwords or links to other files are refused.

## Check what was read

Open the import. Each value shows the cell it came from. Problems are listed under **To check**:

| Label | Meaning |
|---|---|
| Invalid | A student number that is not seven digits. A number with a letter is never changed. |
| Missing | The file has no value there. |
| Duplicate | The same student number or class number appears twice. |
| Uncertain | The text is not clear, or a line could not be read. |
| Inconsistent | The class meets twice on one day. Attendance keeps one record per day. |
| Conflict | A second class starts in the same sheet. Only the first was read. |

## Unknown layout

If MIS renames its labels, the import shows **Unknown layout**. Select **Choose labels** and pick the text that marks each value. New files with the same labels are then read the same way. If a saved format is wrong, choose the labels again under the same name, or select **Stop using** in the list of formats.

## Who can do what

- Administrators can do everything.
- Auditors can see imports and what was read. They cannot upload, choose labels, discard or download the original.
