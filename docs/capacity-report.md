# Capacity report, December 2026

How many people can use the system at the same moment, what gives way first, and what was improved.
Every number was measured on 29 and 30 December 2026 with the tools in [tests/load](../tests/load/README.md),
except where it says *estimate*.

## The answer

"Users" are people who are signed in and busy at the same moment, reading and tapping at a normal pace.
It is not the number of accounts, and not requests per second: 50 busy users make about 9 requests a second.

| Hosting plan | Works well up to | Noticeably slow from | Unusable from |
|---|---|---|---|
| Free (0.1 processor, 512 MB), used now | about 3 | 5 | 10 |
| Starter (0.5 processor, 512 MB) | 25 | 40 | 100 |
| Standard (1 processor, 2 GB) | 50 | 75 | 100 to 150: pages open after 8 to 14 s, and most check-ins fail at 150 |

**Can 100 teachers and 1,000 students use different features at the same moment?** No, not on any of
these plans. With four processors and 24 PHP workers, 250 users still
waited 8.6 s for a typical page. 1,000 users broke it: 73% of requests failed, most with error 502, because the queue
in front of PHP was full. *Estimate:* 1,100 busy users make about 190 requests a second at about 90 ms of processor
time each, so they need roughly 17 processors at full load, and more to stay quick. Schools rarely have everyone
tapping at once, so the number that matters is how many people are busy in the same minute.

**What gives way first is always the processor of the web server.** Memory, database, connections and
network had room to spare on all three plans. **No record was doubled, lost or put in the wrong class in any
run**, also not while the database or the server was being restarted.

## How it was tested

- An isolated copy of the production image (nginx, PHP-FPM with 8 workers, scheduler, queue worker, face
  matcher) with its processor and memory limited to each plan. The network had no way out: the live site and the
  live database were never touched.
- MySQL 8.0 with TLS and 12 ms of travel time per message, which gives the page times seen on the live site.
- 4,000 made-up students, 110 teachers, 1,000 parents, 20 administrators, 600 classes, 192,000 attendance records.
- k6 users who sign in, read, wait and act per role: 80% students, 10% teachers, 8% parents, 2% administrators.
  Students read the changing QR code, send a location and sign with a real key. Teachers start classes, show the
  code, follow and correct attendance, export files. Parents read and send excuses. Administrators search, filter,
  and create, change and delete records.
- 35 seconds for everyone to come in, then 75 seconds measured, unless stated otherwise. A page fails after 30 seconds.

**Limits of these tests.** One laptop (Intel i5-8265U, 8 GB) ran the server, the database and the users, so 1,000
users is the largest step tried; 2,000 and 5,000 were not run. Live runs on Render and TiDB Cloud, whose processors and
distance differ, so read the numbers as a good guide and not as a promise. Phones, their browsers, the face
check, email, SMS, phone alerts and uploads to online storage were left out. Runs disturbed by a sleeping or slowed
laptop were thrown away and are not used here.

## Results by number of users

With the improvements. Times are milliseconds, for the pages and requests of the app itself.

| Plan | Users | Requests/s | Average | P50 | P90 | P95 | P99 | Failed | Web processor | Web memory | Database processor | Connections | Sent |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Free | 3 | 0.6 | 846 | 740 | 1,572 | 1,977 | 3,111 | 0% | 3% | 360 MB | 4% | 8 | 0.1 Mbit/s |
| Free | 5 | 0.8 | 2,417 | 1,037 | 7,610 | 9,667 | 12,903 | 0% | 8% of 10% | 336 MB | 5% | 10 | 0.2 Mbit/s |
| Free | 10 | 0.7 | 11,304 | 9,286 | 23,967 | 26,482 | 29,026 | 0% | 10% of 10% | 389 MB | 5% | 11 | 0.2 Mbit/s |
| Starter | 25 | 4.6 | 1,262 | 578 | 3,311 | 4,039 | 4,976 | 0% | 31% of 50% | 380 MB | 13% | 10 | 1.1 Mbit/s |
| Starter | 40 | 5.5 | 5,263 | 4,777 | 8,360 | 9,618 | 10,558 | 0% | 43% of 50% | 361 MB | 16% | 11 | 1.4 Mbit/s |
| Standard | 50 | 8.8 | 1,325 | 611 | 3,441 | 3,931 | 4,207 | 0% | 55% | 334 MB | 22% | 11 | 2.0 Mbit/s |
| Standard | 75 | 10.3 | 4,296 | 3,663 | 9,465 | 11,426 | 13,274 | 0% | 80% | 377 MB | 26% | 12 | 2.4 Mbit/s |
| Standard | 100 | 9.4 | 8,521 | 8,255 | 11,017 | 11,366 | 11,996 | 0% | 80% | 375 MB | 26% | 11 | 2.6 Mbit/s |
| Standard | 150 | 9.5 | 13,938 | 13,993 | 21,621 | 22,702 | 24,875 | 0% | 90% | 378 MB | 23% | 12 | 2.7 Mbit/s |
| 4 processors, 24 workers | 250 | 23.2 | 8,601 | 8,556 | 11,700 | 12,021 | 12,544 | 0% | 355% | 445 MB | 94% | 28 | 6.5 Mbit/s |
| 4 processors, 24 workers | 1,000 | 84.3, mostly errors | - | - | - | - | - | 73% (502 and time-outs) | 429% | 478 MB | 63% | 28 | 10.5 Mbit/s |

In the two four-processor runs the whole laptop was full, so a real server of that size can do better.
Free ran 90 to 110 seconds per step, Starter and the four-processor runs 60. On Free the first users come in within 20 seconds.

Processor figures are of one whole processor and average the busy part of the run, coming in included. Database
memory stayed under 480 MB. Styles, scripts and pictures (P95 under 100 ms on Standard) are not in these times.

Standard levels off at about **10 requests a second**. More users than that only wait longer.
At 150 users nothing "failed", yet only 7 students got checked in and 190 attempts were refused: the QR
code had already changed when their slow page opened. For attendance, that is the real limit.

### Other situations (Standard)

| Test | Users | Requests/s | P50 | P95 | Failed | Notes |
|---|---|---|---|---|---|---|
| Students only | 60 | 9.2 | 424 | 2,614 | 0% | |
| Teachers only, 30 classes running | 60 | 11.6 | 1,337 | 5,543 | 0% | Most requests per person: the live screen asks every 4 s |
| Parents only | 60 | 5.5 | 824 | 9,017 | 0% | |
| Administrators only | 20 | 2.4 | 394 | 994 | 0% | |
| Everyone signs in within 35 s | 100 | 1.3 | 6,033 | 7,418 | 0% | Checking a password is slow on purpose |
| Sudden crowd: 10 to 100 users in 5 s | 100 | 7.4 | 7,216 | 24,291 | 0% | |
| Everyone on one school Wi-Fi address | 100 | 10.4 | 6,500 | 10,732 | 7.3% | **36% of sign-ins refused** by the limit of 60 a minute per address |
| 11 minutes without a break | 40 | 6.5 | 440 | 823 | 0% | As fast at the end as at the start; memory steady near 305 MB, so no leak |

## When something goes wrong

25 users on one processor; the trouble starts after 60 seconds.

| What happened | What people saw | Back to normal | Records |
|---|---|---|---|
| Database frozen for 20 s | Pages waited up to 22 s, none failed | within 15 s after it woke up | correct |
| Database restarted | Error pages while it was away | within about 30 s, by itself | correct |
| Web server killed in the middle of requests | No answer while it started | within about 15 to 30 s | correct, nothing half saved |
| 200 extra people open the sign-in page | About 5 s per page; all 200 were served | within 15 s after they left | correct |

## The same thing done by many at the same moment

| Test | Result |
|---|---|
| A teacher starts the same class 10 times | One open class; each start replaces the one before |
| A student checks in 10 times | Saved once |
| Teacher marks a student who is checking in | One record |
| QR code replaced 10 times | Only the last code works |
| Class stopped during a check-in | The check-in is refused with a clear message |
| Wrong teacher, wrong student, someone else's child | Refused |
| A parent sends the same excuse 10 times | Saved once |
| An excuse approved and rejected together | The first decision counts, the others are told so |
| Administrators create the same department together | Saved once. Before: error pages for the others. Now: a clear message |

No deadlocks in any run.

## What takes the most work

| Where | What was found | Now |
|---|---|---|
| `routes/console.php`, `attendance:auto-close` and `notifications:send-to-phones` | Two new programs every minute, also with nothing to do. With the rest of the background work: 3,190 ms of processor time a minute, more than half of the Free plan | **Fixed**: 737 ms |
| `docker/start.sh` background programs | Compiled the whole app again at each start (0.27 to 0.35 s) | **Fixed**: kept compiled, about 0.15 s |
| `MarkAbsentStudents`, every half hour | Looked up every student of every finished class again. 15.5 s of processor time and 184 s for 3,305 students | **Fixed**: 1.2 to 4.6 s and 11 to 13 s |
| `GET /admin/attendance` | The list query read all records: 699 ms | **Fixed** with an index: 8.6 ms |
| `GET /my-classes/pdf` and the parent report | Put whole fonts in each file: 932 kB, about 485 ms | **Fixed**: 77 kB, about 340 ms |
| Live update events | Queued although live updates are off | **Fixed**: not queued |
| Two people saving the same new thing | Error 500 | **Fixed**: clear message (`bootstrap/app.php`) |
| `POST /login` | 418 ms of processor time for the password check | Kept: this protects passwords |
| Check-in, 4 steps | About 363 ms of processor time | Kept: these are the security checks |
| `GET /teacher/classroom/{class}?tab=records`, `/teacher/dashboard` | 172 and 114 ms, 35 and 30 queries | Open; no single slow part |
| Database travel time | Each query makes 2 trips, about 24 ms | Open, see below |

## Before and after

The same test on the old and the new version, one after the other.

| Plan, users | | Requests/s | P50 | P95 | Failed | Processor per request |
|---|---|---|---|---|---|---|
| Free, 5 | before | 0.4 | 6,097 ms | 19,106 ms | 2.6% | 233 ms |
| | **after** | **0.8** | **1,037 ms** | **9,667 ms** | **0%** | **111 ms** |
| Starter, 40 | before | 5.5 | 5,336 ms | 8,826 ms | 0% | 101 ms |
| | after | 5.5 | 4,777 ms | 9,618 ms | 0% | 96 ms |
| Standard, 75 | before | 10.4 | 3,980 ms | 7,369 ms | 0% | 93 ms |
| | after | 10.3 | 3,663 ms | 11,426 ms | 0% | 93 ms |

**On Free the server does twice the work and a typical page opens six times faster. On Starter and Standard there is
no real difference** under this load: the small ups and downs are within what two equal runs differ. Free runs vary
the most: in the three runs each version got with 5 users, a typical page took 1.0 to 3.1 s after and 5.6 to 6.9 s before,
and in one of the new runs 4.7% of the requests still took more than 30 s.

The background work used more than half of the Free plan and only a few percent of a whole processor, which is why the
gain is there. The faster attendance list, absence job and PDFs help on every plan, but few people use them at once.

## Advice

1. **Move from Free to Standard before using it with whole classes.** Free gives a tenth of a processor.
   Starter is enough for one class at a time.
2. **Plan for at most 50 busy users on Standard**, 25 on Starter and 3 on Free.
3. For more, add processors and PHP workers together (`PHP_FPM_MAX_CHILDREN`), then measure again.

## Still open

- **Sign-in limit on school Wi-Fi.** 60 sign-ins a minute per address is too few when several classes share one
  address. `LOGIN_IP_RATE_LIMIT` can raise it (up to 300). It is a security setting, so it was left alone.
- **`DB_EMULATE_PREPARES`.** Turning it on made pages 27% faster in a side-by-side test (290 instead of 397 ms). A
  security test in this project requires it to be off, so it was left off.
- **Stopping a class** writes the absences while the teacher waits, about 0.25 s for each absent student.
- **The first absence sweep** of a very busy day is heavy (92 s of processor time for 3,305 absences).
- **PHP keeps working on pages whose visitor has already left**, so an overloaded server needs a moment to catch up.
- Not measured: the live server itself, phones, the face check, and more than 1,000 users.
