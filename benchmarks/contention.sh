#!/usr/bin/env bash
# Runs run.sh with other work competing for the server's cores: at each level,
# HOGS busy loops are pinned to HOG_CPUS (default SERVER_CPUS) while the runtimes are timed. Prints
# req/s, p50 and p99 per level, how much of its idle throughput each runtime
# keeps, and the PAM-to-FrankenPHP ratio round by round.
#
#   FRANKENPHP_BIN=/path/to/frankenphp benchmarks/contention.sh
#
# Environment, with defaults (anything else goes to run.sh unchanged):
#   LEVELS='0 2 3 4 8'   busy loops per level; with SERVER_CPUS=0-3 that is 0%, 50%,
#                        75%, 100% and 200% of the server's cores
#   ROUNDS=5             each round runs every level once, in a rotated order
#   ROUTES=/             routes to time (run.sh's ROUTES)
#   OUT=benchmarks/results/contention-<UTC stamp>
#   JIT=on               run.sh's JIT: off compares the runtimes without the JIT
#
# A round of one level is one run.sh run with ROUNDS=1, so the runtimes are
# timed back to back at the same level; rotating the levels from round to round
# keeps a busy moment of the machine from landing on one level only.
#
# On macOS (no per-process CPU affinity) the loops are not pinned: they compete
# for every core, and the percentages are of all the machine's cores.
set -euo pipefail

bench=$(CDPATH='' cd -- "$(dirname -- "$0")" && pwd)

LEVELS=${LEVELS:-0 2 3 4 8}
ROUNDS=${ROUNDS:-5}
export ROUTES=${ROUTES:-/}
OUT=${OUT:-$bench/results/contention-$(date -u +%Y%m%dT%H%M%SZ)}
export JIT=${JIT:-on}

read -r -a levels <<< "$LEVELS"
if [ "$(uname -s)" = Darwin ]; then
    load_1m() { sysctl -n vm.loadavg | tr -d '{}' | awk '{print $1}'; }
    cpus="0-$(( $(sysctl -n hw.ncpu) - 1 ))" where="machine cores, not pinned"
else
    load_1m() { cut -d' ' -f1 /proc/loadavg; }
    cpus=${SERVER_CPUS:-0-3} where="server cores"
fi
mkdir -p "$OUT"
echo "round,level,load_1m,csv" > "$OUT/runs.csv"

for round in $(seq 1 "$ROUNDS"); do
    shift_by=$(( (round - 1) % ${#levels[@]} ))
    order=("${levels[@]:shift_by}" "${levels[@]:0:shift_by}")
    for level in "${order[@]}"; do
        load=$(load_1m)
        echo "== round $round, $level busy loops (load $load)" >&2
        HOGS=$level ROUNDS=1 RESULTS="$OUT/hogs-$level" "$bench/run.sh" > "$OUT/run-$round-$level.log" 2>&1 || {
            echo "contention.sh: run.sh failed in round $round at level $level; log:" >&2
            tail -20 "$OUT/run-$round-$level.log" >&2
            exit 1
        }
        # the run's CSV: the newest one of the level (run.sh names them by UTC second)
        csv=$(find "$OUT/hogs-$level" -name '*.csv' -newer "$OUT/runs.csv" | sort | tail -1)
        echo "$round,$level,$load,${csv#"$OUT"/}" >> "$OUT/runs.csv"
        touch "$OUT/runs.csv"
    done
done

python3 - "$OUT" "$cpus" "$where" "$JIT" <<'PY' | tee "$OUT/summary.md"
import csv, os, statistics, sys
out, cpus, where, jit = sys.argv[1:5]
if jit == "off":
    print("jit: off (JIT=off): OPcache without the JIT in every runtime, not the production setup\n")
cores = sum(int(b) - int(a) + 1 for a, _, b in (p.partition("-") if "-" in p else (p, "", p) for p in cpus.split(",")))
rows = []
for run in csv.DictReader(open(os.path.join(out, "runs.csv"))):
    for r in csv.DictReader(open(os.path.join(out, run["csv"]))):
        rows.append(dict(r, round=run["round"], level=int(run["level"]), load=float(run["load_1m"])))
with open(os.path.join(out, "all.csv"), "w", newline="") as f:
    w = csv.DictWriter(f, fieldnames=list(rows[0]))
    w.writeheader()
    w.writerows(rows)
runtimes = list(dict.fromkeys(r["runtime"] for r in rows))
routes = list(dict.fromkeys(r["route"] for r in rows))
levels = sorted({r["level"] for r in rows})
med = statistics.median
def cell(route, runtime, level):
    return [r for r in rows if r["route"] == route and r["runtime"] == runtime and r["level"] == level]
for route in routes:
    print(f"### `{route}`, {cores} {where}\n")
    print("| Busy loops | Runtime | req/s median | req/s min | p50 ms | p99 ms (median) | p99 ms (max) | kept of idle req/s | errors |")
    print("|---:|---|---:|---:|---:|---:|---:|---:|---|")
    for level in levels:
        for runtime in runtimes:
            rs = cell(route, runtime, level)
            if not rs:
                continue
            rps = [float(r["rps"]) for r in rs]
            idle = cell(route, runtime, levels[0])
            kept = med(rps) / med(float(r["rps"]) for r in idle) if idle else float("nan")
            errors = sorted({r["errors"] for r in rs} - {"0"})
            print(f"| {level} ({100 * level // cores}%) | {runtime} | {med(rps):,.0f} | {min(rps):,.0f} | "
                  f"{med(float(r['p50_ms']) for r in rs):.2f} | {med(float(r['p99_ms']) for r in rs):.2f} | "
                  f"{max(float(r['p99_ms']) for r in rs):.2f} | {kept:.0%} | {'; '.join(errors) or 'none'} |")
    if len(runtimes) > 1:
        a, b = runtimes[0], runtimes[1]
        print(f"\n| Busy loops | {a} ÷ {b} req/s, per round | median | load (1 min) per round |")
        print("|---:|---|---:|---|")
        for level in levels:
            by_round = {}
            for r in rows:
                if r["route"] == route and r["level"] == level:
                    by_round.setdefault(r["round"], {})[r["runtime"]] = r
            ratios = [(float(x[a]["rps"]) / float(x[b]["rps"]), x[a]["load"]) for x in by_round.values() if a in x and b in x]
            print(f"| {level} | {', '.join(f'{q:.2f}×' for q, _ in ratios)} | {med(q for q, _ in ratios):.2f}× | {', '.join(f'{l:.1f}' for _, l in ratios)} |")
    print()
PY
