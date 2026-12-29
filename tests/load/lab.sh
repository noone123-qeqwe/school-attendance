#!/usr/bin/env bash
# The isolated load test lab. Nothing in it can reach the internet, the live site or the live database.
#   lab.sh build <context>   the image, from a folder holding the code, vendor and public/build
#   lab.sh up [image]        database, QR board and app
#   lab.sh size <cpus> <MB>  give the app the CPU and memory of a hosting plan
#   lab.sh delay <ms>        travel time of every message from the database
#   lab.sh stages <prefix> "10 25 50" [VAR=value ...]
#   lab.sh run <name> [VAR=value ...]   one k6 run (see README.md), with measurements and a data check
#   lab.sh cost [times]      processor time and queries of each page
#   lab.sh meter [on]        processor time of every request during a run
#   lab.sh races             the same action many times at the same moment
#   lab.sh trouble <kind>    dbhang, dbrestart, appcrash or crowd in the middle of a run
#   lab.sh beside, pair      two versions next to each other, page by page
#   lab.sh down              removes everything the lab made
set -euo pipefail
export MSYS_NO_PATHCONV=1
HERE=$(cd "$(dirname "$0")" && pwd -W 2>/dev/null || pwd)
DATA=${LOAD_DATA:?Set LOAD_DATA to an empty work folder outside the project}
IMAGE=${LOAD_IMAGE:-attendance-loadtest:base}
NET=loadtest
mkdir -p "$DATA/out"
[ -f "$DATA/app.key" ] || echo "base64:$(openssl rand -base64 32)" > "$DATA/app.key"
if [ ! -f "$DATA/device-key.pem" ]; then
    openssl genpkey -algorithm EC -pkeyopt ec_paramgen_curve:P-256 -out "$DATA/device-key.pem" 2>/dev/null
    openssl pkcs8 -topk8 -nocrypt -in "$DATA/device-key.pem" -outform DER | openssl base64 -A > "$DATA/device-key.b64"
fi

# The live database connection is encrypted and checks the certificate, so the lab's is too.
if [ ! -f "$DATA/tls/server.pem" ]; then
    mkdir -p "$DATA/tls"; ( cd "$DATA/tls"
    openssl req -x509 -newkey rsa:2048 -nodes -days 30 -subj "/CN=Load test CA" -keyout ca.key -out ca.pem 2>/dev/null
    openssl req -newkey rsa:2048 -nodes -subj "/CN=loadtest-db" -keyout server.key -out server.csr 2>/dev/null
    printf 'subjectAltName=DNS:loadtest-db' > san; openssl x509 -req -days 30 -in server.csr -CA ca.pem -CAkey ca.key -CAcreateserial -extfile san -out server.pem 2>/dev/null )
fi

# As on the live server (docker/start.sh, render.yaml), except: mail, SMS, push, uploads to S3 and the
# human check are off or local, and cookies are not marked Secure because the lab has no HTTPS.
ENVS=(-e APP_NAME=LoadTest -e APP_ENV=production -e APP_DEBUG=false -e APP_KEY="$(cat "$DATA/app.key")" -e APP_URL=https://loadtest.local
    -e APP_TIMEZONE=Asia/Manila -e CLIENT_IP_HEADER=CF-Connecting-IP -e LOG_CHANNEL=stderr -e LOG_LEVEL=error
    -e SESSION_DRIVER=database -e SESSION_ENCRYPT=true -e SESSION_SECURE_COOKIE=false -e CACHE_STORE=${CACHE_STORE:-file} -e QUEUE_CONNECTION=database
    -e DB_CONNECTION=mysql -e DB_HOST=loadtest-db -e DB_PORT=3306 -e DB_DATABASE=loadtest -e DB_USERNAME=loadtest -e DB_PASSWORD=loadtest -e DB_PERSISTENT=true
    -e MYSQL_ATTR_SSL_CA=/tls/ca.pem -v "$DATA/tls/ca.pem:/tls/ca.pem:ro"
    -e LOGIN_IP_RATE_LIMIT=${LOGIN_IP_RATE_LIMIT:-60} -e BCRYPT_ROUNDS=12 -e MAIL_MAILER=array -e SMS_ENABLED=false -e PEER_SNAP_ENABLED=false
    -e BROADCAST_CONNECTION=null -e WEBAUTHN_RP_ID=loadtest.local -e WEBAUTHN_ALLOWED_ORIGINS=https://loadtest.local -e PORT=80
    -e PHP_FPM_MAX_CHILDREN=${PHP_FPM_MAX_CHILDREN:-8} -e PHP_FPM_START_SERVERS=${PHP_FPM_START_SERVERS:-3}
    -e PHP_FPM_MIN_SPARE_SERVERS=${PHP_FPM_MIN_SPARE_SERVERS:-2} -e PHP_FPM_MAX_SPARE_SERVERS=${PHP_FPM_MAX_SPARE_SERVERS:-5})
tool() { docker run --rm --network $NET "${ENVS[@]}" -v "$HERE:/load:ro" -v "$DATA:/data" --entrypoint php "$IMAGE" -d memory_limit=1500M /load/seed.php "$@"; }
sql() { docker exec loadtest-db mysql -uloadtest -ploadtest loadtest -N -e "$1" 2>/dev/null; }

main() {   # read whole before it runs, so editing this file never breaks a run
case "${1:-}" in
build)
    docker build -f "$2/Dockerfile.load" -t "$IMAGE" "$2" ;;
up)
    docker network inspect $NET >/dev/null 2>&1 || docker network create --internal $NET >/dev/null
    docker inspect loadtest-db >/dev/null 2>&1 || docker run -d --name loadtest-db --network $NET --memory 900m -v loadtest-db:/var/lib/mysql -v "$DATA/tls:/certs:ro" \
        -e MYSQL_ROOT_PASSWORD=loadtest -e MYSQL_DATABASE=loadtest -e MYSQL_USER=loadtest -e MYSQL_PASSWORD=loadtest \
        --entrypoint sh mysql:8.0 -c 'mkdir -p /tls && cp /certs/* /tls && chown mysql /tls/* && chmod 600 /tls/*.key && exec docker-entrypoint.sh "$@"' sh \
        mysqld --ssl-ca=/tls/ca.pem --ssl-cert=/tls/server.pem --ssl-key=/tls/server.key --performance-schema=OFF --innodb-buffer-pool-size=256M --skip-log-bin --innodb-flush-log-at-trx-commit=2 --innodb-redo-log-capacity=512M --max-connections=151 >/dev/null
    docker rm -f loadtest-board >/dev/null 2>&1 || true
    docker run -d --name loadtest-board --network $NET --network-alias board -v "$HERE:/load:ro" -v "$DATA:/data" --entrypoint python3 "$IMAGE" /load/board.py >/dev/null
    until sql 'select 1' >/dev/null; do sleep 2; done
    docker rm -f loadtest-app >/dev/null 2>&1 || true
    docker run -d --name loadtest-app --network $NET --network-alias app --memory 2g --memory-swap 2g "${ENVS[@]}" "$IMAGE" >/dev/null
    for i in $(seq 450); do docker exec loadtest-app curl -sf -o /dev/null http://localhost/up 2>/dev/null && break; docker inspect -f '{{.State.Running}}' loadtest-app | grep -q true || { docker logs --tail 5 loadtest-app; exit 1; }; sleep 2; done
    docker exec loadtest-app curl -s -o /dev/null -w 'app answers %{http_code}\n' http://localhost/up ;;
size)
    docker update --cpus "$2" --memory "$3m" --memory-swap "$3m" loadtest-app >/dev/null; echo "$2 $3" > "$DATA/size"; echo "app: $2 CPU, $3 MB" ;;
delay)
    docker run --rm --network container:loadtest-db --cap-add NET_ADMIN -u 0 -v "$HERE:/load:ro" --entrypoint python3 "$IMAGE" /load/delay.py "$2" ;;
cost)
    # The processor time and database questions of each page, opened one at a time.
    times=${2:-10}; ask() { docker exec loadtest-board python3 /load/cost.py "$@"; }
    cpu() { docker exec loadtest-app sh -c "awk '/^usage_usec/{print \$2}' /sys/fs/cgroup/cpu.stat"; }
    asked() { sql "show global status where Variable_name in ('Questions')" | cut -f2; }
    background() { docker exec loadtest-app sh -c "pkill -$1 -f 'artisan (schedule|queue)'" || true; }
    background STOP; trap 'background CONT' EXIT    # so only the pages are measured
    docker exec loadtest-board sh -c 'rm -f /tmp/*.pickle'
    for r in student teacher parent admin; do ask $r SIGNIN 1; done
    while read -r r p; do ask "$r" "$p" 8 >/dev/null; done < "$HERE/pages.txt"
    printf '%-8s %-38s %6s %8s %8s %8s %8s\n' role page code 'cpu ms' queries 'page ms' 'kB sent'
    while read -r r p; do
        ask "$r" "$p" 6 >/dev/null; q=$(asked); c=$(cpu)
        out=($(ask "$r" "$p" "$times")); c2=$(cpu); q2=$(asked)
        printf '%-8s %-38s %6s %8s %8s %8s %8s\n' "$r" "$p" "${out[0]}" $(( (c2 - c) / times / 1000 )) $(( (q2 - q) / times )) "${out[1]}" $(( out[2] / 1024 ))
    done < "$HERE/pages.txt" ;;
stages)
    # stages <prefix> "<users ...>" [VAR=value ...]   stops at the first level that clearly fails
    prefix=$2; levels=$3; shift 3
    for n in $levels; do
        bash "$0" run "$prefix-$n" USERS="$n" "$@"
        "${PYTHON:-python3}" "$HERE/report.py" --failed "$DATA/out" "$prefix-$n" && { echo "Stopped: $n users is past the limit."; break; }
    done; echo "STAGES DONE" ;;
seed) tool seed ;;
run)
    name=$2; shift 2; vars=(); for v in "$@"; do vars+=(-e "$v"); done
    # A fresh start for every run: no old sessions, sign-ins or limits, nothing still running from the
    # last one, and the code already loaded, as on a server that has been up for a while.
    # The jobs of every :00 and :30 are measured on their own, so no run may overlap them by chance.
    while m=$(( 10#$(date +%M) % 30 )); [ $m -ge ${QUIET_FROM:-27} ] || [ $m -lt 2 ]; do sleep 5; done
    read -r cpus memory < "$DATA/size"
    docker update --cpus 3 loadtest-app >/dev/null; sleep 6
    tool prepare
    docker exec loadtest-app sh -c 'rm -rf storage/framework/cache/data/*; rm -rf storage/app/private/excuse*' || true
    docker exec loadtest-board curl -s -X POST -H 'Content-Length: 0' http://localhost:9000/clear
    for p in /up /login /login /login /login /login /login /login /login; do docker exec loadtest-board curl -s -o /dev/null -H 'X-Forwarded-Proto: https' "http://app$p" & done; wait
    docker update --cpus "$cpus" loadtest-app >/dev/null; echo "$name on $cpus CPU, $memory MB"
    since=$(date -u +%Y-%m-%dT%H:%M:%SZ)
    before=$(sql "show global status where Variable_name in ('Questions','Innodb_deadlocks','Innodb_row_lock_waits','Innodb_row_lock_time','Aborted_connects','Slow_queries','Com_insert','Com_update','Com_select')")
    used() { docker exec loadtest-app sh -c "awk '/^usage_usec/{print \$2}' /sys/fs/cgroup/cpu.stat"; }; used0=$(used)
    sql 'set global max_connections=151' || true
    ( while :; do docker stats --no-stream --format '{{.Name}} {{.CPUPerc}} {{.MemUsage}} {{.NetIO}} {{.PIDs}}'; done > "$DATA/out/$name.stats" 2>/dev/null ) & stats=$!
    ( while :; do sql "show global status where Variable_name in ('Threads_connected','Threads_running','Questions')" | tr '\n\t' '  '; date +%s; sleep 3; done > "$DATA/out/$name.db" ) & db=$!
    timeout 1500 docker exec loadtest-board timeout 1500 python3 /load/speed.py > "$DATA/out/$name.speed" 2>/dev/null & speed=$!
    docker run --rm --name loadtest-k6 --network $NET --memory ${K6_MEMORY:-1300m} -v "$HERE:/load:ro" -v "$DATA:/data" -u 0 -e OUT="$name" "${vars[@]}" grafana/k6:latest run --quiet --no-usage-report /load/users.js > "$DATA/out/$name.log" 2>&1 || echo "k6 ended with $?"
    echo $(( $(used) - used0 )) > "$DATA/out/$name.cpu"
    kill $stats $db $speed 2>/dev/null || true; docker exec loadtest-board pkill -f speed.py || true
    { echo "$before"; echo ---; sql "show global status where Variable_name in ('Questions','Innodb_deadlocks','Innodb_row_lock_waits','Innodb_row_lock_time','Aborted_connects','Slow_queries','Com_insert','Com_update','Com_select')"; } > "$DATA/out/$name.sql"
    docker logs --since "$since" loadtest-app > "$DATA/out/$name.applog" 2>&1 || true
    docker inspect loadtest-app --format 'running={{.State.Running}} oomkilled={{.State.OOMKilled}} restarts={{.RestartCount}}' > "$DATA/out/$name.state"
    tool verify > "$DATA/out/$name.verify" || true
    "${PYTHON:-python3}" "$HERE/report.py" "$DATA/out" "$name" ;;
beside)
    # beside <name> <image tag> [VAR=value ...]: a second version next to the first, for "pair"
    name=$2; tag=$3; shift 3; more=(); for v in "$@"; do more+=(-e "$v"); done
    docker rm -f "loadtest-$name" >/dev/null 2>&1 || true
    docker run -d --name "loadtest-$name" --network $NET --network-alias "$name" --cpus 1 --memory 512m "${ENVS[@]}" "${more[@]}" "attendance-loadtest:$tag" >/dev/null
    until docker exec "loadtest-$name" curl -sf -o /dev/null http://localhost/up 2>/dev/null; do sleep 2; done; echo "$name answers" ;;
pair)
    # pair <rounds> <name> <name> ...: the same pages on all versions in turn, so a slow moment of the computer hits all alike
    rounds=$2; shift 2
    use() { docker exec "loadtest-$1" sh -c "awk '/^usage_usec/{print \$2}' /sys/fs/cgroup/cpu.stat"; }
    page() { docker exec -e APP="$1" loadtest-board python3 /load/cost.py "$2" "$3" "$4"; }
    tool prepare
    for n in "$@"; do docker exec "loadtest-$n" sh -c "pkill -STOP -f 'artisan (schedule|queue)'" || true; done
    docker exec loadtest-board sh -c 'rm -f /tmp/*.pickle'; for r in student teacher parent admin; do page "$1" $r SIGNIN 1; done
    while read -r r p; do for n in "$@"; do page "$n" "$r" "$p" 8 >/dev/null; done; done < "$HERE/pages.txt"
    for i in $(seq "$rounds"); do while read -r r p; do for n in "$@"; do
        a=$(use "$n"); read -r code ms _ < <(page "$n" "$r" "$p" 8); echo "$n|$p|$code|$ms|$(( ($(use "$n") - a) / 8000 ))"
    done; done < "$HERE/pages.txt"; done > "$DATA/out/pair.txt"
    for n in "$@"; do docker exec "loadtest-$n" sh -c "pkill -CONT -f 'artisan (schedule|queue)'" || true; done
    awk -F'|' '{k=$2; if (!(k in o)) {o[k]=++c; l[c]=k} v[$1]; t[k,$1]+=$4; u[k,$1]+=$5; m[k,$1]++; T[$1]+=$4; U[$1]+=$5; M[$1]++}
        END {for (i=1;i<=c;i++) {printf "%-42s", l[i]; for (n in v) printf " | %s %5.0f ms, %4.0f cpu", n, t[l[i],n]/m[l[i],n], u[l[i],n]/m[l[i],n]; print ""} printf "%-42s","all pages"; for (n in v) printf " | %s %5.0f ms, %4.0f cpu", n, T[n]/M[n], U[n]/M[n]; print ""}' "$DATA/out/pair.txt" ;;
meter)
    # on: write the processor time of every request from now on | (nothing): show it, most expensive first
    if [ "${2:-}" = on ]; then
        docker cp -q "$HERE/meter.php" loadtest-app:/tmp/meter.php
        docker exec loadtest-app sh -c 'rm -f /tmp/meter.log; echo auto_prepend_file=/tmp/meter.php > /usr/local/etc/php/conf.d/zz-meter.ini; kill -USR2 $(pgrep -o php-fpm)'; sleep 3
    else
        docker exec loadtest-app awk -F'\t' '{k=$1" "$2" "$3; n[k]++; c[k]+=$4; w[k]+=$5; t+=$4} END {for (k in n) printf "%5.1f%% %6d x %6.0f ms processor %7.0f ms total  %s\n", 100*c[k]/t, n[k], c[k]/n[k], w[k]/n[k], k}' /tmp/meter.log | sort -rn | head -${2:-40}
    fi ;;
trouble)
    # trouble <kind> [VAR=value ...]: a normal run in which something goes wrong after 60 seconds, shown in steps of 15 seconds
    kind=$2; shift 2
    ( until docker exec loadtest-k6 true 2>/dev/null; do sleep 1; done; sleep 60
      case "$kind" in
      dbhang) docker pause loadtest-db; sleep 20; docker unpause loadtest-db ;;
      dbrestart) docker restart -t 10 loadtest-db; bash "$0" delay "${DELAY:-12}" ;;
      appcrash) docker restart -t 0 loadtest-app ;;
      crowd) docker run --rm --name loadtest-burst --network $NET --memory 500m -v "$HERE:/load:ro" grafana/k6:latest run --quiet --no-usage-report /load/burst.js ;;
      esac ) > "$DATA/out/trouble-$kind.did" 2>&1 & did=$!
    bash "$0" run "trouble-$kind" RAMP=25 HOLD=140 STEPS=11 "$@"; wait $did; tail -n 3 "$DATA/out/trouble-$kind.did" ;;
races)
    tool prepare; docker exec loadtest-board curl -s -X POST -H 'Content-Length: 0' http://localhost:9000/clear
    docker exec loadtest-app sh -c 'rm -rf storage/framework/cache/data/*' || true
    docker run --rm --name loadtest-k6 --network $NET --memory 1300m -v "$HERE:/load:ro" -v "$DATA:/data" -u 0 grafana/k6:latest run --quiet --no-usage-report /load/races.js 2>&1 | sed -n 's/.*msg="\(.*\)" source=console/\1/p'
    tool verify ;;
down)
    docker rm -f $(docker ps -aq --filter name=^loadtest-) loadtest-k6 loadtest-app loadtest-board loadtest-db 2>/dev/null || true
    docker volume rm loadtest-db 2>/dev/null || true; docker network rm $NET 2>/dev/null || true ;;
*) sed -n 2,16p "$0" ;;
esac
}
main "$@"; exit
