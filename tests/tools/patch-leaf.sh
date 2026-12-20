#!/bin/sh
# Applies tests/tools/leaf-worker-runtimes.patch to vendor/leafs/leaf until a
# leafs/leaf release ships App::handleWorkerRequest(). Idempotent.
set -eu

root=$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)
leaf="$root/vendor/leafs/leaf"

if grep -q 'function handleWorkerRequest' "$leaf/src/App.php"; then
    echo "leafs/leaf already has App::handleWorkerRequest()"
    exit 0
fi

patch --batch --forward --silent -d "$leaf" -p1 < "$root/tests/tools/leaf-worker-runtimes.patch"
grep -q 'function handleWorkerRequest' "$leaf/src/App.php"
echo "patched leafs/leaf with tests/tools/leaf-worker-runtimes.patch"
