# Test classes and accounts

`php artisan test-data` makes a small set of classes, teachers and students for testing, and removes them again. Run it from the `school_attendance` folder.

## Commands

| What you want | Command |
| --- | --- |
| Make the test data | `php artisan test-data create` |
| Make it with two weeks of past attendance | `php artisan test-data create --history=2` |
| Give every class to one teacher | `php artisan test-data create --teacher=jovelyn` |
| Give the classes back to the two test teachers | `php artisan test-data create --teacher=test` |
| See what is there and check it | `php artisan test-data status` |
| Open one class now, also on a holiday | `php artisan test-data open --class=TEST-IT111-1A --until=2026-12-31` |
| Close it early | `php artisan test-data close` |
| Remove all of it | `php artisan test-data reset` |
| Remove it and start fresh | `php artisan test-data refresh --history=2` |

- Running `create` again repairs what is missing. It never adds anything twice.
- Without `--teacher`, the classes stay with the teacher who has them now.
- `reset` also removes everything done with the test accounts: check-ins, sessions, excuses, notes and alerts.
- The activity log keeps its lines about what the test accounts did. Nothing else is left.
- Classes are put in free hours of the chosen teacher.
- Attendance can be started, and students can check in, only while the class is scheduled. To test at another hour, use `open`. It works for one test class at a time, for up to seven days, and ends by itself.
- If the current term is already over, the past attendance covers its last weeks.

## What it makes

Eight classes in the current term, two meetings a week each, with five students per section.

| Section | Classes | Students | Test teacher |
| --- | --- | --- | --- |
| TEST BSIT 1-A | TEST-IT111-1A, TEST-IT112-1A | 9900101 to 9900105 | TEST-T1 |
| TEST BSIT 1-B | TEST-IT111-1B, TEST-IT112-1B | 9900106 to 9900110 | TEST-T1 |
| TEST BSIT 2-A | TEST-IT211-2A, TEST-IT212-2A | 9900111 to 9900115 | TEST-T2 |
| TEST BSIT 2-B | TEST-IT211-2B, TEST-IT212-2B | 9900116 to 9900120 | TEST-T2 |

## Signing in

Use the student number or teacher ID above. On a local database the password for all of them is `TestAccount#2026`. Change it with `--password=`.

This file is public, so that password is refused on any other database. There, the command makes a random password and shows it once. Running `create` again keeps it; add `--password=` to set a new one.

## How it stays apart from real records

- Every test record is on a fixed list in `app/Services/TestDataService.php`. Only those are changed or removed.
- It stops, and saves nothing, if a real record already uses one of the codes or numbers, or if a real student would land in a test class or the other way round.
- An existing teacher's account is never changed. They only get the classes.
- Test accounts use `example.com` addresses, which cannot receive mail.
- The BSIT course is added only if the school does not have it. `reset` removes it again, unless something real uses it by then.

## On the live database

The command refuses any database that is not local unless you add `--live`, and then asks before it continues. While the test data is there:

- Totals and reports for the school include the test students.
- Test students who miss a class are marked absent like anyone else, and the teacher can get alerts about them.

Remove it with `php artisan test-data reset --live` when testing is done.
