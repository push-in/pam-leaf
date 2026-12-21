#!/bin/sh
# Applies the worker-mode patches proposed upstream to a vendor/ directory
# (this package's by default) until Leaf releases ship them. Idempotent.
#
#   tests/tools/patch-leaf.sh [vendor directory]
#
# - leafs/leaf: App::handleWorkerRequest() and App::finishWorkerRequest(), and
#   the Secure session cookie worked out per request (leaf-worker-runtimes.patch);
# - leafs/session, when installed: a session closed with close() opens again on
#   the visitor's next request in the same worker (leaf-session-worker-reset.patch).
set -eu

tools=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
vendor=${1:-$tools/../../vendor}

apply() { # package marker patch
    dir="$vendor/$1"
    if [ ! -d "$dir" ]; then
        return 0
    fi
    if grep -rqF "$2" "$dir/src"; then
        echo "$1 already has $2"
        return 0
    fi
    patch --batch --forward --silent -d "$dir" -p1 < "$tools/$3"
    grep -rqF "$2" "$dir/src"
    echo "patched $1 with tests/tools/$3"
}

apply leafs/leaf 'function handleWorkerRequest' leaf-worker-runtimes.patch
apply leafs/session 'function resetRequestState' leaf-session-worker-reset.patch
