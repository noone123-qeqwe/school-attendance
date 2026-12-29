"""Prints one line per run, and with -v the slowest requests, from the files lab.sh wrote."""
import json, re, sys
from pathlib import Path


def usage(path, name):
    cpu, mem, net = [], [], []
    for line in path.read_text(errors="ignore").splitlines():
        m = re.search(re.escape(name) + r" ([\d.]+)% ([\d.]+)(\w+) / \S+ ([\d.]+)(\w+) / ([\d.]+)(\w+)", line)
        if m:
            cpu.append(float(m[1]))
            mem.append(float(m[2]) * {"GiB": 1024, "MiB": 1, "KiB": 1 / 1024}.get(m[3], 1))
            unit = {"GB": 1000, "MB": 1, "kB": 0.001, "B": 1e-6}
            net.append(float(m[6]) * unit.get(m[7], 1))
    return cpu, mem, net


def load(out, name):
    d = json.loads((out / f"{name}.json").read_text())
    m = d["metrics"]
    c = d["config"]
    row = {"run": name, "users": c["USERS"]}
    s = m.get("steady_ms", {})
    a = m.get("app_ms", {})
    row.update(req=a.get("count", 0), rps=round(s.get("count", 0) / max(1, c["HOLD"]), 1), avg=s.get("avg", 0), p50=s.get("med", 0), p90=s.get("p(90)", 0),
               p95=s.get("p(95)", 0), p99=s.get("p(99)", 0), max=a.get("max", 0),
               fail=100 * m.get("app_failed", {}).get("rate", 0), sfail=100 * m.get("steady_failed", {}).get("rate", 0),
               signin_ok=100 * m.get("signin_ok", {}).get("rate", 0), signin95=m.get("signin_ms", {}).get("p(95)", 0),
               checkins=m.get("checkin_saved", {}).get("count", 0), check95=m.get("checkin_ms", {}).get("p(95)", 0), retry=m.get("checkin_retry", {}).get("count", 0),
               codes={k[7:]: v["count"] for k, v in m.items() if k.startswith("status_")})
    for part in ("app", "db", "k6"):
        cpu, mem, net = usage(out / f"{name}.stats", f"loadtest-{part}")
        busy = cpu[len(cpu) // 4:] or [0]
        row[f"{part}_cpu"] = sum(busy) / len(busy)
        row[f"{part}_mem"] = max(mem or [0])
        row[f"{part}_net"] = (net[-1] - net[0]) if net else 0
    conn = [int(x) for x in re.findall(r"Threads_connected (\d+)", (out / f"{name}.db").read_text())]
    run = [int(x) for x in re.findall(r"Threads_running (\d+)", (out / f"{name}.db").read_text())]
    row["conn"], row["running"] = max(conn or [0]), max(run or [0])
    b, e = (dict(re.findall(r"(\w+)\t(\d+)", p)) for p in (out / f"{name}.sql").read_text().split("---"))
    row["sql"] = {k: int(e[k]) - int(b.get(k, 0)) for k in e}
    row["state"] = (out / f"{name}.state").read_text().strip()
    try:
        row["verify"] = json.loads((out / f"{name}.verify").read_text())
    except ValueError:
        row["verify"] = {}
    speed = [float(x) for x in (out / f"{name}.speed").read_text().split()] if (out / f"{name}.speed").exists() else []
    row["speed"] = sorted(speed)[len(speed) // 2] if speed else 0
    used = out / f"{name}.cpu"
    row["cpu_each"] = int(used.read_text()) / 1000 / max(1, row["req"]) if used.exists() else 0
    row["names"] = {k[2:]: v for k, v in m.items() if k.startswith("r_")}
    return row


if __name__ == "__main__":
    args = [a for a in sys.argv[1:] if a != "-v"]
    if args[0] == "--failed":
        # Exit 0 when the run is so far gone that a bigger one would tell nothing new.
        r = load(Path(args[1]), args[2])
        sys.exit(0 if r["fail"] > 25 or r["p95"] > 25000 or r["signin_ok"] < 50 else 1)
    out = Path(args[0])
    for name in args[1:]:
        r = load(out, name)
        print(f"\n{r['run']}: {r['users']} users | {r['rps']} req/s | ms avg {r['avg']:.0f} p50 {r['p50']:.0f} p90 {r['p90']:.0f} p95 {r['p95']:.0f} p99 {r['p99']:.0f} max {r['max']:.0f} | failed {r['fail']:.2f}% (steady {r['sfail']:.2f}%)")
        print(f"  sign-in ok {r['signin_ok']:.1f}% p95 {r['signin95']:.0f} ms | check-ins {r['checkins']} p95 {r['check95']:.0f} ms, retries {r['retry']} | codes {r['codes']}")
        print(f"  app cpu {r['app_cpu']:.0f}% mem {r['app_mem']:.0f} MB sent {r['app_net']:.0f} MB | db cpu {r['db_cpu']:.0f}% mem {r['db_mem']:.0f} MB conn {r['conn']} running {r['running']} | k6 cpu {r['k6_cpu']:.0f}% mem {r['k6_mem']:.0f} MB")
        print(f"  sql {r['sql']} | {r['state']}")
        print(f"  processor time per request {r['cpu_each']:.0f} ms | computer speed: {r['speed']:.1f} ms for the fixed work")
        print("  data", {k: v for k, v in r["verify"].items() if v})
        steps = json.loads((out / f"{name}.json").read_text())["metrics"]
        for k in sorted(k for k in steps if k.startswith("step_") and steps[k].get("count")):
            v, b = steps[k], steps.get("stepbad_" + k[5:], {}).get("rate", 0)
            print(f"    {int(k[5:]) * 15:4} s: {v['count']:4} answers, p50 {v['med']:6.0f} p95 {v['p(95)']:6.0f} ms, failed {100 * b:4.1f}%")
        if "-v" in sys.argv:
            for k, v in sorted(r["names"].items(), key=lambda x: -x[1]["avg"] * x[1]["count"])[:22]:
                print(f"    {k:18} n {v['count']:6} avg {v['avg']:7.0f} p95 {v['p(95)']:7.0f}")
