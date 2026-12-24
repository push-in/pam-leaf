#!/usr/bin/env bash
# End to end: a fresh Leaf application with pam-leaf, served by `pam` over HTTP.
#
#   tests/tools/e2e.sh [leaf constraint]
#
# Needs pam, php and composer on the PATH. Leaf releases without
# App::handleWorkerRequest() get tests/tools/leaf-worker-runtimes.patch, after
# checking that pam-leaf refuses to serve them.
set -euo pipefail

package=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
leaf=${1:-^5.2}
port=${PAM_LEAF_E2E_PORT:-18431}
app=$(mktemp -d)
server=

cleanup() {
    [ -z "${PAM_LEAF_E2E_KEEP:-}" ] || echo "e2e: keeping $app" >&2
    if [ -n "$server" ] && kill -0 "$server" 2>/dev/null; then
        kill -TERM "$server" 2>/dev/null || true
        wait "$server" 2>/dev/null || true
    fi
    [ -n "${PAM_LEAF_E2E_KEEP:-}" ] || rm -rf "$app"
}
trap cleanup EXIT

fail() {
    echo "e2e: $*" >&2
    [ -f "$app/server.log" ] && sed 's/^/server: /' "$app/server.log" >&2
    exit 1
}

# the package as Composer installs it from Packagist: without its own vendor/
mkdir "$app/pam-leaf"
tar -C "$package" --exclude=./vendor --exclude=./.git --exclude=./composer.lock \
    --exclude=./.phpstan-cache --exclude=./.phpunit.cache --exclude=./.pam-runtime -cf - . | tar -C "$app/pam-leaf" -xf -

cd "$app"
cat > composer.json <<JSON
{
    "require": {"leafs/leaf": "$leaf", "leafs/session": "^5.2", "pushinbr/pam-leaf": "0.1.0"},
    "repositories": [{"type": "path", "url": "pam-leaf", "options": {"symlink": false, "versions": {"pushinbr/pam-leaf": "0.1.0"}}}]
}
JSON
composer update --no-interaction --no-progress --quiet
cp "$package/tests/Fixtures/e2e-index.php" index.php
mkdir sessions

if ! grep -q 'function handleWorkerRequest' vendor/leafs/leaf/src/App.php; then
    # this Leaf cannot be driven by PAM: pam-leaf must refuse, never serve it
    status=0
    timeout 60 vendor/bin/pam-leaf start --workers 1 --port "$port" > server.log 2>&1 || status=$?
    [ "$status" -ne 0 ] || fail "pam-leaf served a Leaf without App::handleWorkerRequest()"
    grep -q 'pam-leaf needs App::handleWorkerRequest()' server.log || fail "no reason given for refusing this Leaf"
    echo "ok - refuses leafs/leaf $(composer show leafs/leaf | sed -n 's/^versions : \* //p')"

fi
"$package/tests/tools/patch-leaf.sh" vendor > /dev/null

vendor/bin/pam-leaf start --workers 1 --port "$port" > server.log 2>&1 &
server=$!

base="http://127.0.0.1:$port"
for _ in $(seq 1 100); do
    curl -fs -o /dev/null "$base/" && break
    kill -0 "$server" 2>/dev/null || fail "pam-leaf exited before serving"
    sleep 0.1
done

# check NAME EXPECTED-STATUS EXPECTED-BODY-SUBSTRING [curl arguments...]
check() {
    local name=$1 status=$2 body=$3
    shift 3
    local got
    got=$(curl -s -o body.out -D headers.out -w '%{http_code}' "$@")
    [ "$got" = "$status" ] || fail "$name: status $got, expected $status"
    [ -z "$body" ] || grep -qF -- "$body" body.out || fail "$name: body $(head -c 200 body.out)"
    echo "ok - $name"
}

header() {
    grep -qiF -- "$1" headers.out || fail "header $1 missing: $(tr -d '\r' < headers.out)"
}

check 'boots once and serves JSON' 200 '"boots":1' "$base/"
header 'content-type: application/json'
check 'query string' 200 '"q":"a b"' "$base/?q=a%20b"
check 'signs a visitor in' 200 '"me":"ada"' "$base/login/ada"
check 'the next visitor is not signed in' 200 '"me":null' "$base/me"
check 'POST JSON and request headers' 200 '"body":{"a":1},"header":"yes"' \
    -X POST -H 'Content-Type: application/json' -H 'X-Test: yes' -d '{"a":1}' "$base/echo"
check 'redirect' 302 '' "$base/redirect"
header 'location: /?q=moved'
check 'exit() ends the request' 409 'stopped here' "$base/exit"
check "an exception gets Leaf's error page" 500 '<!doctype html>' "$base/boom"
header 'content-type: text/html; charset=UTF-8'
check "a missing route gets Leaf's 404 page" 404 '<!doctype html>' "$base/nope"
check 'an echoed body is labelled text/html' 200 '<p>echoed</p>' "$base/echo-html"
header 'content-type: text/html; charset=UTF-8'
check 'the worker survived every request' 200 '"boots":1' "$base/"

# leafs/session: a session closed with close() opens again on the next request
jar=(-b cookies.txt -c cookies.txt)
check 'a visitor signs in with a session' 200 '"user":"ada"' "${jar[@]}" "$base/session/login/ada"
check 'close() lets go of the session' 200 '"user":"ada","closed":true' "${jar[@]}" "$base/session/close"
check "the visitor's next request opens the session again" 200 '"user":"ada"' "${jar[@]}" "$base/session/me"
check 'another visitor has no session' 200 '"user":null' "$base/session/me"

# concurrent visitors in one worker: served one at a time, each with its own
# request. A blocking wait holds the worker anyway; a PAM async wait lets PAM
# start the next request unless pam-leaf limits the worker to one at a time.
visitors() { # blocking|async
    local i started elapsed expected
    started=$(date +%s.%N)
    for i in $(seq 1 10); do
        curl -s -H "X-User: h$i" -b "u=c$i" "$base/visitor?wait=$1&u=q$i" > "visitor-$i.out" &
        pids[$i]=$!
    done
    wait "${pids[@]}"
    elapsed=$(echo "$(date +%s.%N) - $started" | bc)
    for i in $(seq 1 10); do
        expected="[\"q$i\",\"h$i\",\"c$i\"]"
        grep -qF "{\"own\":$expected,\"now\":$expected}" "visitor-$i.out" \
            || { [ "$1" = async ] && grep -qF 'the response was lost' "visitor-$i.out"; } \
            || fail "$1 visitor $i got $(head -c 200 "visitor-$i.out")"
    done
    # each request waits 0.2 s: one at a time takes at least 10 × 0.2 s
    [ "$(echo "$elapsed >= 2" | bc)" = 1 ] || fail "10 $1 visitors took ${elapsed}s: served concurrently"
    echo "ok - 10 concurrent visitors ($1 wait), one at a time (${elapsed:0:4}s), none gets another's request"
}
visitors blocking
visitors async

# PAM 2.2.43 keeps a handler's output buffers across async waits and takes output
# written past them into the body: from that release both cases below must get
# their body. Before it (README, "Known limitations"), a route that waits on a
# PAM async API loses pam-leaf's buffer and Leaf's send() writes the body past
# PAM; pam-leaf must answer 500 and say why, never an empty 200.
pam_version=$("${PAM_BINARY:-pam}" --version | awk '{print $2}')
keeps_buffers=false
if printf '%s\n' 2.2.43 "$pam_version" | sort -V -C; then
    keeps_buffers=true
fi

got=$(curl -s -o body.out -w '%{http_code}' "$base/wait")
if [ "$got" != 200 ] && [ "$keeps_buffers" = true ]; then
    fail "async wait: status $got on pam $pam_version, which keeps the buffers"
fi
if [ "$got" = 200 ]; then
    grep -qF '"waited":true' body.out || fail "async wait: 200 with body $(head -c 200 body.out)"
    echo "ok - a route that waits on Pam\\Async gets its body (PAM keeps the buffer)"
else
    [ "$got" = 500 ] || fail "async wait: status $got"
    grep -qF 'the response was lost' body.out || fail "async wait: 500 body $(head -c 200 body.out)"
    grep -qF 'pam-leaf: the response of GET /wait was written past' server.log || fail "async wait: nothing in the log"
    echo "ok - a route that waits on Pam\\Async gets a 500 that says why (PAM before 2.2.43)"
fi
check 'the worker goes on after the lost response' 200 '"boots":1' "$base/"

# A route that ends every buffer, PAM's included, writes past PAM. A PAM that
# takes that output into the body answers it as is; an older one hands it to
# the worker's stdout, and pam-leaf must answer 500 and say why.
got=$(curl -s -o body.out -w '%{http_code}' "$base/drain")
if [ "$got" != 200 ] && [ "$keeps_buffers" = true ]; then
    fail "drained buffers: status $got on pam $pam_version, which takes the output"
fi
if [ "$got" = 200 ]; then
    [ "$(cat body.out)" = drained-body ] || fail "drained buffers: 200 with body $(head -c 200 body.out)"
    ! grep -qF 'pam-leaf: the response of GET /drain' server.log || fail "drained buffers: a delivered body was logged as lost"
    ! grep -qF drained-body server.log || fail "drained buffers: the body reached the worker's stdout"
    echo "ok - a route that ends every buffer gets its body (PAM takes it)"
else
    [ "$got" = 500 ] || fail "drained buffers: status $got"
    grep -qF 'the response was lost' body.out || fail "drained buffers: 500 body $(head -c 200 body.out)"
    # a PAM that took the body into the response must not get a 500 on top of it
    ! grep -qF drained-body body.out || fail "drained buffers: a 500 after a body that was delivered"
    grep -qF 'pam-leaf: the response of GET /drain was written past' server.log || fail "drained buffers: nothing in the log"
    echo "ok - a route that ends every buffer gets a 500 that says why (older PAM)"
fi
check 'the worker goes on after ending every buffer' 200 '"boots":1' "$base/"

if grep -q 'boot output' server.log; then
    fail "boot output reached the server log"
fi
if grep -qF '"me":' server.log; then
    fail "a response body reached the worker's stdout"
fi

kill -TERM "$server"
wait "$server" || true
server=
# the whole cluster, not just pam-leaf: nothing may keep serving the port
for _ in $(seq 1 50); do
    curl -s -o /dev/null --max-time 1 "$base/" || break
    sleep 0.1
done
! curl -s -o /dev/null --max-time 1 "$base/" || fail "PAM still serves $base after SIGTERM to pam-leaf"
echo "ok - stops on SIGTERM"

# production: Leaf's error page tells nothing about the code
: > server.log
APP_ENV=production vendor/bin/pam-leaf start --workers 1 --port "$port" > server.log 2>&1 &
server=$!
for _ in $(seq 1 100); do
    curl -fs -o /dev/null "$base/" && break
    kill -0 "$server" 2>/dev/null || fail "pam-leaf exited before serving"
    sleep 0.1
done
check 'APP_ENV=production: an exception gets a 500' 500 '' "$base/boom"
for leak in RuntimeException e2e-index.php '#0 '; do
    ! grep -qF -- "$leak" body.out || fail "APP_ENV=production error page shows $leak"
done
echo "ok - APP_ENV=production: the error page shows no exception, path or stack"
kill -TERM "$server"
wait "$server" || true
server=
