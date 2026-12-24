# MIS import: how it is built

```
upload -> mis_documents (original on the private disk)
       -> ProcessMisImport job -> SpreadsheetReader -> MasterListReader -> mis_import_rows
```

| Part | Job |
|---|---|
| `MisImportService` | Upload, read, map, retry and discard. Writes only to the `mis_*` tables. |
| `SpreadsheetReader` | Decides the format from the content, refuses unsafe files, returns plain text cells (`MisSheet`). Never runs formulas. |
| `MasterListReader` | Finds labels and headings by their text and returns one class with its students and issues. |
| `MisValues` | Reads terms, times, days and year levels. Returns null when the text is not clear. |

| Table | Holds |
|---|---|
| `mis_documents` | Original name, private path, SHA-256, suggested keep date |
| `mis_import_batches` | One reading of a file: status, counts, labels found |
| `mis_import_rows` | One row per class or student. `fields` holds `raw`, `value` and `cell` for each field. |
| `mis_mapping_profiles` | Saved label choices, with versions |

## Statuses

`received -> processing -> needs_mapping | needs_review | failed`. `needs_mapping`, `needs_review` and `failed` can become `rejected` (Discarded). `failed` can go back to `received`. `MisImportStatus::canBecome()` holds the rules; Phase 3 adds the approval statuses there.

## Adding things

- **A file format:** return `MisSheet` objects from `SpreadsheetReader`.
- **A document type:** add a reader beside `MasterListReader`, and set the batch `category`.

## Limits

2 MB per file, 20 files per upload, 5,000 rows per sheet, 100,000 cells per file, 20 MB unzipped.

`retain_until` is the recommended date from decision D9: the end of the next term, if that term exists. **Nothing deletes files yet.**
