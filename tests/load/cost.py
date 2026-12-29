"""Signs in once per role and opens one page again and again, one at a time. Used by "lab.sh cost" to price each page."""
import http.client, json, os, pickle, re, sys, time, urllib.parse

role, path, times = sys.argv[1], sys.argv[2], int(sys.argv[3])
data = json.load(open("/data/users.json"))
row = data.get(role, [["", "", ""]])[2 if role == "teacher" else 0] if role != "guest" else ["", "", ""]
store = f"/tmp/{role}.pickle"
base = {"X-Forwarded-Proto": "https", "CF-Connecting-IP": {"student": "13.0.0.1", "teacher": "13.0.0.2", "parent": "13.0.0.3", "admin": "13.0.0.4", "guest": "13.0.0.5"}[role], "Accept-Encoding": "gzip"}
if role == "student":
    base["X-Device-Key"] = row[2]
link = http.client.HTTPConnection(os.environ.get("APP", "app"), timeout=60)
jar = pickle.load(open(store, "rb")) if os.path.exists(store) else {}


def ask(method, url, body=None, headers=None):
    h = dict(base, Cookie="; ".join(f"{k}={v}" for k, v in jar.items()), **(headers or {}))
    if body is not None:
        body = urllib.parse.urlencode(body)
        h["Content-Type"] = "application/x-www-form-urlencoded"
    link.request(method, url, body, h)
    r = link.getresponse()
    text = r.read()
    if r.headers.get("Content-Encoding") == "gzip":
        import gzip
        size, text = len(text), gzip.decompress(text)
    else:
        size = len(text)
    for c in r.headers.get_all("Set-Cookie") or []:
        k, v = c.split(";")[0].split("=", 1)
        jar[k] = v
    return r.status, text.decode(errors="ignore"), size, r.headers.get("Location", "")


token = lambda t: (re.search(r'name="csrf-token" content="([^"]+)"', t) or [None, ""])[1]
if path == "SIGNIN":
    jar.clear()
    page = ask("GET", "/login")
    r = ask("POST", "/login", {"_token": token(page[1]), "identifier": row[0], "password": data["password"], "device_key": row[2] if role == "student" else ""})
    if role == "admin":
        page = ask("GET", "/admin/2fa")
        r = ask("POST", "/admin/2fa", {"_token": token(page[1]), "otp": row[1]})
    pickle.dump(jar, open(store, "wb"))
    print(role, "signed in", r[0], r[3])
    sys.exit()
path = path.replace("{class}", str(row[1])).replace("{child}", str(row[1]))
spent = []
for _ in range(times):
    a = time.time()
    r = ask("GET", path, headers={"Accept": "application/json", "X-Requested-With": "XMLHttpRequest"} if path.startswith(("/notifications/poll", "/attendance/av", "/student/active")) else None)
    spent.append((time.time() - a) * 1000)
spent.sort()
print(r[0], round(spent[len(spent) // 2]), r[2], r[3])
