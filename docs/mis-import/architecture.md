# MIS import: how it is built

```
upload -> mis_documents (original on the private disk)
       -> ProcessMisImport job -> SpreadsheetReader -> MasterListReader -> mis_import_rows
       -> ImportPlanner (reads only) + ImportChoices (admin decisions)
       -> ImportApplier -> subjects, schedules, enrollments + mis_import_changes
```

| Part | Job |
|---|---|
| `MisImportService` | Upload, read, map, retry, import again and discard. Writes only to the `mis_*` tables. |
| `SpreadsheetReader` | Decides the format from the content, refuses unsafe files, returns plain text cells (`MisSheet`). Never runs formulas. |
| `MasterListReader` | Finds labels and headings by their text and returns one class with its students and issues. |
| `MisValues` | Reads terms, times, days and year levels. Returns null when the text is not clear. |
| `MisNames` | Compares "Surname, First M." with account names: same, unclear or different. |
| `StudentMatcher` | Finds each student's account by the project owner's rules. |
| `ImportPlanner` | Works out what would change, what blocks it, and a hash of the whole plan. |
| `ImportChoices` | Saves an admin's decisions in `mis_import_rows.choice`, beside the original text. |
| `ImportApplier` | Applies an approved plan and undoes it. The only class that writes to live tables. |

| Table | Holds |
|---|---|
| `mis_documents` | Original name, private path, SHA-256, suggested keep date |
| `mis_import_batches` | One reading of a file: status, counts, labels found |
| `mis_import_rows` | One row per class or student. `fields` holds `raw`, `value` and `cell` for each field. |
| `mis_mapping_profiles` | Saved label choices, with versions |
| `mis_aliases` | Printed teacher names, and wrong student numbers with their names, linked to accounts |
| `mis_import_changes` | Every live record an import changed, before and after |

## Statuses

`received -> processing -> needs_mapping | needs_review | failed`. `needs_mapping`, `needs_review` and `failed` can become `rejected` (Discarded). `failed` can go back to `received`. `needs_review` can become `applied`, and `applied` can become `rolled_back` (Undone). `MisImportStatus::canBecome()` holds the rules.

## Apply and undo

- Approving and applying are one step in one database transaction, so there is no separate "approved" status and no job. A class list is small enough for one request.
- The page sends the hash of the plan it showed. `ImportApplier` takes `ClassScheduleLock`, locks the classes, plans again and refuses if the hash differs.
- A class is found by term + section number. Its code is `WPD-1404`, or `WPD-1404-2627-2` when that code was used before, also by a deleted class. Attendance is stored by class code, so a code is never used twice.
- A deleted MIS class is restored, because it still holds its section number.
- Undo restores a value only while it still equals the imported one. `enrollments.created_at` is restored too, because absences count only after it.
- Attendance, sessions, warnings and `users` are never written.

## Adding things

- **A file format:** return `MisSheet` objects from `SpreadsheetReader`.
- **A document type:** add a reader beside `MasterListReader`, and set the batch `category`.

## Limits

2 MB per file, 20 files per upload, 5,000 rows per sheet, 100,000 cells per file, 20 MB unzipped.

`retain_until` is the recommended date from decision D9: the end of the next term, if that term exists. **Nothing deletes files on a schedule yet.** An admin can delete an import that was never applied. Its rows go, and its file too unless another import uses it. The audit log keeps the event. Applied and undone imports stay.
