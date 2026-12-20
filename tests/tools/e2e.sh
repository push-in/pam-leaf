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
    "require": {"leafs/leaf": "$leaf", "pushinbr/pam-leaf": "0.1.0"},
    "repositories": [{"type": "path", "url": "pam-leaf", "options": {"symlink": false, "versions": {"pushinbr/pam-leaf": "0.1.0"}}}]
}
JSON
composer update --no-interaction --no-progress --quiet
cp "$package/tests/Fixtures/e2e-index.php" index.php

if ! grep -q 'function handleWorkerRequest' vendor/leafs/leaf/src/App.php; then
    # this Leaf cannot be driven by PAM: pam-leaf must refuse, never serve it
    status=0
    timeout 60 vendor/bin/pam-leaf start --workers 1 --port "$port" > server.log 2>&1 || status=$?
    [ "$status" -ne 0 ] || fail "pam-leaf served a Leaf without App::handleWorkerRequest()"
    grep -q 'pam-leaf needs App::handleWorkerRequest()' server.log || fail "no reason given for refusing this Leaf"
    echo "ok - refuses leafs/leaf $(composer show leafs/leaf | sed -n 's/^versions : \* //p')"

    patch --batch --forward --silent -d vendor/leafs/leaf -p1 < "$package/tests/tools/leaf-worker-runtimes.patch"
fi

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

if grep -q 'boot output' server.log; then
    fail "boot output reached the server log"
fi
if grep -qF '"me":' server.log; then
    fail "a response body reached the worker's stdout"
fi

kill -TERM "$server"
wait "$server" || true
server=
echo "ok - stops on SIGTERM"
