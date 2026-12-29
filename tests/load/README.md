# Load tests

How many people can use the system at the same time, and what breaks first. The tests run against a
copy of the production server in Docker, on a network without a way out: they cannot reach the live
site, the live database or the internet. Never point them at the live site.

The last results are in [docs/capacity-report.md](../../docs/capacity-report.md).

## What runs

| Container | What it is |
|---|---|
| `loadtest-app` | The production image with the code of this folder, started by `docker/start.sh` as on the live server |
| `loadtest-db` | MySQL 8.0 with TLS. The live database is TiDB Cloud, which speaks the same language |
| `loadtest-board` | Stands in for the classroom screen: students read the current QR code from it |
| `loadtest-k6` | The people. Exists only during a run |

`seed.php` makes up 4,000 students in 100 sections, 110 teachers, 1,000 parents, 20 administrators,
600 classes and 192,000 attendance records. It refuses to work on any other database.

One virtual user is one person who signs in, reads pages, waits as people do, and does what their
role does. Students read the code on the classroom screen, send their location and sign the request
with a real key, so every check that runs in school runs here too. A number of **users** is not a
number of requests: with normal reading time, 25 users make about 4 requests a second.

## Run it

Needs Docker, Python 3, Git Bash and the images `mysql:8.0` and `grafana/k6:latest`.

```bash
export LOAD_DATA=/some/empty/folder        # keys and results, outside the project
bash tests/load/lab.sh build <context>     # a folder with the code, vendor and public/build
bash tests/load/lab.sh up
bash tests/load/lab.sh seed
bash tests/load/lab.sh size 0.5 512        # the CPU and memory of the hosting plan
bash tests/load/lab.sh delay 12            # ms between app and database, as measured for the live site
bash tests/load/lab.sh stages mine "10 25 50 100"
bash tests/load/lab.sh races               # the same thing done by many at the same moment
bash tests/load/lab.sh down
```

`stages` stops by itself when a step is past the limit. One step on its own, with options:

```bash
bash tests/load/lab.sh run spike-100 USERS=100 SCENARIO=spike
```

| Option | Meaning | Normally |
|---|---|---|
| `USERS` | People at the same time | 10 |
| `SCENARIO` | `mixed`, `login`, `checkin`, `browse` or `spike` | `mixed` |
| `RAMP`, `HOLD` | Seconds until everyone is in, and seconds measured after that | 45, 90 |
| `PACE` | 1 is normal reading time, 0.3 is in a hurry | 1 |
| `ONLY` | One role: `student`, `teacher`, `parent`, `admin` | 80 / 10 / 8 / 2 % |
| `SHARED_IP=1` | Everyone behind one school Wi-Fi address | an address each |

Other tools: `lab.sh cost` prices each page, and `lab.sh meter on`, a run, then `lab.sh meter` lists
the processor time of every request in that run.

## Read the results

- `steady` numbers leave out the time in which people are still coming in.
- After each run `seed.php verify` looks for doubled, lost or misplaced records. Anything other than
  `0` in a `doubled_…` or `…_in_wrong_…` line is a bug.
- `computer speed` is the time of a fixed piece of work. A hot or busy computer gets slower, so only
  compare runs in which it is about the same.
