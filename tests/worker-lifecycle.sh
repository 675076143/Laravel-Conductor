#!/bin/sh
set -eu
dir=$(dirname "$CONDUCTOR_TEST_SOCKET")
test -f "$dir/isolated-test"
export CONDUCTOR_WORK_TEST="$dir"
mkdir -p "$dir/storage/framework"
cp tests/fixtures/worker.php "$dir/artisan"
php tests/fixtures/worker.php &
manager=$!
trap 'kill -TERM "$manager" 2>/dev/null || true' EXIT
count() { find "$dir" -name "$1-*" | wc -l; }
await_count() {
    for i in $(seq 1 35); do
        if [ "$(count "$1")" -eq "$2" ]; then return; fi
        sleep 1
    done
    echo "Timed out waiting for $2 $1"; exit 1
}
# Four consecutive memory exits must not trigger exponential crash delay.
await_count live 11
victim=$(grep -l '^critical$' "$dir"/live-*)
kill -KILL "${victim##*-}"
await_count live 12
php -r '$r=new Redis; $r->connect(getenv("CONDUCTOR_TEST_SOCKET")); $r->rPush("fixture:queues:smart-default","1","2","3","4");'
await_count live 14
php -r '$r=new Redis; $r->connect(getenv("CONDUCTOR_TEST_SOCKET")); $r->del("fixture:queues:smart-default");'
# A fresh collector snapshot acknowledges the two additional workers before shrink.
php -r '$r=new Redis; $r->connect(getenv("CONDUCTOR_TEST_SOCKET"));
$s=unserialize($r->get("fixture:test:v1"));
$s["fleet"]["instances"]["a/smart-worker"]["queues"]["redis / smart-default"]=4;
$r->setex("fixture:test:v1",90,serialize($s));'
await_count finished 2
kill -TERM "$manager"
wait "$manager"
trap - EXIT
test "$(count finished)" -eq 9
test ! -s "$dir/storage/framework/conductor.pid"
echo "Worker startup, crash recovery, burst, shrink and graceful shutdown passed"
