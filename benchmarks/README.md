# Benchmark

`run.sh` serves one Leaf application, [`app/index.php`](app/index.php), with each runtime below and loads every route with [wrk](https://github.com/wg/wrk).

| Runtime | How the app runs |
|---|---|
| pam-leaf | `pam vendor/bin/pam-leaf start --workers 4`, PAM's own PHP 8.5 |
| FrankenPHP | worker mode with 4 workers ([`conf/Caddyfile`](conf/Caddyfile)), Leaf's own FrankenPHP loop; the worker sits inside `php_server` with `match *` and the file server off, so every request goes straight to the worker without a file lookup, as in the worker example of its [performance docs](https://frankenphp.dev/docs/performance/) ("send all requests directly to the worker"); its official static build, linked against musl (see below), PHP 8.6.1. FrankenPHP raises the thread count to 8 (its log: `total_threads 8, worker_threads 4`), and the 4 workers serve every request |
| nginx + PHP-FPM | `pm = static` with 4 children over a Unix socket ([`conf/`](conf)), PHP 8.5 built from php.net |

All of them run the same `vendor/` directory: Leaf 5.2.0 with the worker-runtime patch pam-leaf needs (it does not touch the classic request cycle PHP-FPM uses). All three get the PHP settings a `pam start` worker runs with: OPcache on, the tracing JIT with a 128 MiB buffer, no timestamp checks ([`conf/php.ini`](conf/php.ini) for PHP-FPM, `php_ini` in [`conf/Caddyfile`](conf/Caddyfile) for FrankenPHP, which loads no php.ini). `pam start` sets those in its workers itself (`pamc_enable_server_opcache` in PAM's `c/src/start.c`).

The PHP-FPM build carries only the extensions Leaf needs (20). PAM's PHP loads 56 (`intl`, `gd`, `curl`, PDO drivers and so on), so its memory figure includes extensions this app never uses.

## Method

- The server runs on CPUs `0-3` and wrk on `4-5` (`taskset`), so they never share a core.
- Each route gets 5 s of warm-up, then `wrk -t2 -c64 -d20s --latency`.
- Before the first round, the script reads the PHP settings of a live worker of each runtime (the app's `/settings` route, not timed), writes them to the `.env` file and stops if the OPcache and JIT settings differ between runtimes or the JIT is off ([`settings_gate.py`](settings_gate.py), tested by `python3 -m unittest discover -s benchmarks`).
- Before timing a route, the script checks that it answers `200` with `application/json`, and the same body as the other runtimes. A misrouted server answers fast too.
- Memory is the PSS (proportional set size) of every process the server runs, read right after each route. Pages that workers share are counted once.
- Rounds alternate the runtimes (A B C, A B C, ...) so that a busy moment of the machine does not land on one of them only. The tables show the median of the rounds (`ROUNDS`, 3 by default).

Rerun it:

```sh
PHP_FPM_BIN=/path/to/php-fpm NGINX_BIN=/path/to/nginx FRANKENPHP_BIN=/path/to/frankenphp \
    benchmarks/run.sh
```

A runtime without a binary is skipped. `benchmarks/results/` keeps the raw CSV and the machine details of every run.

### With other work on the server's cores

`contention.sh` runs `run.sh` while busy loops (`sh -c 'while :; do :; done'`, default priority) compete with the server for its cores: they are pinned to `SERVER_CPUS`, and wrk keeps its own cores. Each level is a number of loops: with `SERVER_CPUS=0-3`, the default `LEVELS='0 2 3 4 8'` is 0%, 50%, 75%, 100% and 200% of the server's cores. The loops start once the server answers and stop before it does, so warm-up and timing both run under the same load.

```sh
FRANKENPHP_BIN=/path/to/frankenphp benchmarks/contention.sh
```

Each round runs every level once, as one `run.sh` run with `ROUNDS=1`, so the runtimes are timed back to back at the same level. The order of the levels rotates from round to round. The summary shows, per level, the median and the lowest req/s, p50 and p99, how much of its own idle req/s each runtime keeps, and the PAM-to-FrankenPHP ratio round by round with the machine's load. `benchmarks/results/contention-*/` keeps every run's CSV and `.env`, `all.csv` with every row, and `summary.md`. `ROUTES` (default `/`) and `ROUNDS` (default 5) change what is timed.

### On macOS

Both scripts run on macOS with its own bash 3.2, `wrk` from Homebrew and a FrankenPHP build for macOS. macOS has no per-process CPU affinity, so nothing is pinned there: `SERVER_CPUS`, `CLIENT_CPUS` and `HOG_CPUS` are ignored, and the busy loops, the server and wrk share every core. The levels then count loops against all of the machine's cores. Memory is the RSS of the server's processes (`ps -o rss=`), because macOS has no PSS: shared pages count once per process, so it is not comparable with the Linux figures. The `.env` file records all of this, and the CPU from `sysctl`. Read the PAM-to-FrankenPHP ratio round by round rather than the req/s, all the more on a shared CI machine.

The `Contention benchmark (macOS)` workflow ([`.github/workflows/contention-macos.yml`](../.github/workflows/contention-macos.yml), manual) runs `contention.sh` on a GitHub macOS arm64 runner with the pinned pam and FrankenPHP releases (its `jit` input sets `JIT`), and uploads the results and `summary.md` as an artifact.

### Without the JIT

`JIT=off` (for `run.sh` and `contention.sh`; the default is `JIT=on`) gives every runtime OPcache without the JIT: `opcache.jit=disable` and no JIT buffer, with `-d` for pam and PHP-FPM and in the Caddyfile for FrankenPHP. The settings check then requires the JIT to be off in every runtime instead of on. Use it to compare against a PHP that has no JIT, such as PAM's macOS build, with the same settings on both sides. It is not the production setup: the `.env` file, the medians and `summary.md` say `JIT=off` at the top.

## Results

Run of 26 December 2026 ([raw CSV](results/20261226T155313Z.csv), [machine details and settings](results/20261226T155313Z.env)): pam 2.2.43, FrankenPHP 1.14.2 (its static build, PHP 8.6.1, Caddy 2.11.9), PHP-FPM 8.5.14, nginx 1.30.9, Leaf 5.2.0, 4 workers, 5 rounds (`ROUNDS=5`). The machine is an Intel Core i7-1255U laptop chip (12 threads, Linux 7.0) that was running other jobs: its load average was 3.7 at the start. Treat the figures as ratios on one machine, not as absolute numbers.

PHP settings, read by the script from a live worker of each runtime before timing:

| Setting | pam-leaf | FrankenPHP | PHP-FPM |
|---|---|---|---|
| PHP | 8.5.14 (`embed`) | **8.6.1** (`frankenphp`) | 8.5.14 (`fpm-fcgi`) |
| OPcache | on | on | on |
| `opcache.jit` | tracing (on) | tracing (on) | tracing (on) |
| JIT buffer | 128 MiB | 128 MiB | 128 MiB |
| `opcache.validate_timestamps` | off | off | off |
| `memory_limit`, `realpath_cache_size` | 128M, 4096K | 128M, 4096K | 128M, 4096K |
| extensions loaded | 56 | 79 | 20 |

| Route | Runtime | req/s (median) | req/s (min–max) | p50 ms | p99 ms | memory MiB (PSS) | processes | errors |
|---|---|---:|---:|---:|---:|---:|---:|---|
| `/` | pam | 65,292 | 51,227–79,885 | 0.91 | 3.60 | 37.7 | 6 | none |
| `/users/42?fields=name,email` | pam | 43,368 | 31,555–53,337 | 1.34 | 4.55 | 44.6 | 6 | none |
| `/posts?page=3` | pam | 22,424 | 18,719–24,344 | 2.50 | 6.40 | 45.0 | 6 | none |
| `/` | frankenphp | 26,415 | 24,127–29,028 | 2.24 | 8.11 | 130.3 | 1 | none |
| `/users/42?fields=name,email` | frankenphp | 20,519 | 18,871–23,989 | 2.95 | 9.70 | 430.3 | 1 | none |
| `/posts?page=3` | frankenphp | 14,024 | 12,741–14,988 | 4.34 | 12.04 | 429.7 | 1 | none |
| `/` | fpm | 11,025 | 8,325–11,334 | 5.46 | 14.98 | 21.1 | 8 | none |
| `/users/42?fields=name,email` | fpm | 8,537 | 7,548–10,132 | 7.07 | 14.24 | 21.8 | 8 | none |
| `/posts?page=3` | fpm | 6,774 | 5,470–7,838 | 9.14 | 15.05 | 21.8 | 8 | none |

Ratios of req/s within each round (the script prints them):

| Route | pam-leaf ÷ FrankenPHP | pam-leaf ÷ PHP-FPM | FrankenPHP ÷ PHP-FPM |
|---|---|---|---|
| `/` | 1.78× to 3.13× (median 2.71×) | 4.65× to 7.15× (6.85×) | 2.14× to 3.17× (2.60×) |
| `/users/42` | 1.41× to 2.30× (2.18×) | 3.11× to 6.22× (5.42×) | 2.21× to 2.80× (2.48×) |
| `/posts` | 1.25× to 1.75× (1.60×) | 2.39× to 3.71× (3.34×) | 1.91× to 2.33× (2.07×) |

- **pam-leaf and FrankenPHP** both boot Leaf once per worker, and both run each request through the same Leaf method (`App::handleWorkerRequest()`, from FrankenPHP's own loop or from pam-leaf's). What differs is the server around PHP, and its fixed cost per request weighs most on the plain JSON route and least on `/posts`, where building and encoding 50 records takes a larger share. pam-leaf's p99 latency was lower than FrankenPHP's in all 15 route-rounds.
- **The Caddyfile matters:** FrankenPHP's fastest documented setup for an app served by one worker script puts the worker inside `php_server` with `match *`, which hands every request to the worker without looking at the disk ([performance docs](https://frankenphp.dev/docs/performance/); the [config reference](https://frankenphp.dev/docs/config/) says `match` overrides `try_files`). Earlier runs used slower setups: a bare `php_server`, which looks the request path up on disk before falling back to `index.php` ([`results/20261224T152330Z.csv`](results/20261224T152330Z.csv)), then the worker in the global `frankenphp` block with `php_server { file_server off; try_files index.php }` ([`results/20261224T174721Z.csv`](results/20261224T174721Z.csv)), which still opens the script file on every request. FrankenPHP's median on `/` went from 13,334 to 18,344 to 26,415 req/s across the three, and the pam-leaf ÷ FrankenPHP median from 3.48× to 3.21× to 2.71× (on `/posts`: 2.23× to 2.10× to 1.60×). The runs had different background load (load average 17 on 24 December, 3.7 for this run), so take the direction from them, not the size. Measured side by side on a minimal worker script (one connection, `strace -c`), `match *` removed 16 of the 48 syscalls FrankenPHP made per request, all of them the lookup and opening of the script file, and 23% to 33% of its CPU time per request.
- **FrankenPHP and PHP-FPM:** FrankenPHP served 1.9× to 3.2× the requests of PHP-FPM, round by round.
- On every route, pam-leaf's slowest round served more requests per second than either other runtime's fastest round.
- **Memory:** PHP-FPM uses the least, about 21 MiB for 4 children and nginx, against 38 to 45 MiB for PAM's master, front and 4 workers (part of that is the 36 extra extensions in PAM's PHP, see above). FrankenPHP runs as one process of about 130 MiB at the first route; under load it settles near 430 MiB and stays there (428 to 434 MiB in every later route-round of this run), so it is not growing per request.
- FrankenPHP runs PHP 8.6.1, the PHP of its official static build; the other two run PHP 8.5.14. No 8.5 build of FrankenPHP 1.14.2 was used. That build is linked against musl; FrankenPHP's [performance docs](https://frankenphp.dev/docs/performance/) say PHP is slower on musl and recommend a glibc build in production, so a glibc build may narrow the gap.
- The three servers answer each route with the same bytes: the script compares every body with the first runtime's and stops if one differs.

Earlier runs, [`results/20261224T012809Z.csv`](results/20261224T012809Z.csv) (without FrankenPHP) and [`results/20261224T134603Z.csv`](results/20261224T134603Z.csv), gave PHP-FPM and FrankenPHP OPcache without the JIT and with timestamp checks, while `pam start` turns the JIT on in its workers. They are kept as raw data but do not compare like for like. [`results/20261224T152330Z.csv`](results/20261224T152330Z.csv) had the same settings as this run but the bare `php_server` Caddyfile described above, and [`results/20261224T174721Z.csv`](results/20261224T174721Z.csv) the `try_files` one.

### Results with other work on the server's cores

Run of 29 December 2026: pam 2.2.43 and FrankenPHP 1.14.2 (PHP 8.6.1), same machine and settings as above, route `/`, 5 rounds ([raw data](results/contention-20261229/)). The machine was also busy with other services: its 1-minute load at the start of each run is in the last column, and the ratios round by round are the figures to read.

| Busy loops | Runtime | req/s median | req/s min | p50 ms | p99 ms (median) | p99 ms (max) | kept of idle req/s | errors |
|---:|---|---:|---:|---:|---:|---:|---:|---|
| 0 (0%) | pam | 27,564 | 9,417 | 1.72 | 18.17 | 60.82 | 100% | none |
| 0 (0%) | frankenphp | 18,054 | 11,432 | 3.17 | 15.08 | 39.10 | 100% | none |
| 2 (50%) | pam | 19,929 | 13,903 | 2.55 | 17.14 | 35.71 | 72% | none |
| 2 (50%) | frankenphp | 10,334 | 2,892 | 5.46 | 27.97 | 133.74 | 57% | none |
| 3 (75%) | pam | 15,766 | 9,867 | 3.87 | 19.67 | 48.76 | 57% | none |
| 3 (75%) | frankenphp | 6,642 | 5,680 | 8.53 | 39.50 | 50.93 | 37% | none |
| 4 (100%) | pam | 14,515 | 8,230 | 3.99 | 22.83 | 56.83 | 53% | none |
| 4 (100%) | frankenphp | 6,601 | 4,535 | 8.71 | 40.62 | 61.57 | 37% | none |
| 8 (200%) | pam | 10,201 | 5,393 | 5.97 | 31.36 | 63.24 | 37% | none |
| 8 (200%) | frankenphp | 4,938 | 2,807 | 11.48 | 54.54 | 117.64 | 27% | none |

| Busy loops | pam ÷ frankenphp req/s, per round | median | load (1 min) per round |
|---:|---|---:|---|
| 0 | 0.66×, 1.99×, 1.34×, 2.08×, 1.86× | 1.86× | 9.7, 32.7, 29.7, 20.6, 29.8 |
| 2 | 4.81×, 1.70×, 2.09×, 2.25×, 1.73× | 2.09× | 14.1, 34.8, 25.9, 15.5, 27.7 |
| 3 | 1.74×, 2.07×, 2.59×, 2.42×, 2.48× | 2.42× | 23.4, 32.2, 27.4, 18.5, 29.5 |
| 4 | 2.00×, 1.81×, 2.39×, 2.43×, 2.02× | 2.02× | 33.5, 28.1, 20.3, 23.9, 28.7 |
| 8 | 1.94×, 1.92×, 2.52×, 1.89×, 1.98× | 1.94× | 36.5, 32.7, 25.0, 20.0, 22.6 |

With every loop on one core (`HOG_CPUS=0`, so the percentages count the loops against the 4 server cores), 3 rounds ([raw data](results/contention-20261229-onecore/)):

| Busy loops | Runtime | req/s median | req/s min | p50 ms | p99 ms (median) | p99 ms (max) | kept of idle req/s | errors |
|---:|---|---:|---:|---:|---:|---:|---:|---|
| 0 (0%) | pam | 39,577 | 38,469 | 1.28 | 8.42 | 11.52 | 100% | none |
| 0 (0%) | frankenphp | 23,153 | 19,318 | 2.54 | 12.40 | 15.31 | 100% | none |
| 1 (25%) | pam | 28,413 | 27,704 | 1.59 | 11.53 | 13.10 | 72% | none |
| 1 (25%) | frankenphp | 11,222 | 10,711 | 5.01 | 25.07 | 34.91 | 48% | none |
| 2 (50%) | pam | 25,802 | 19,138 | 1.85 | 18.17 | 24.96 | 65% | none |
| 2 (50%) | frankenphp | 15,328 | 15,025 | 3.72 | 19.90 | 21.00 | 66% | none |
| 4 (100%) | pam | 25,934 | 22,550 | 1.75 | 19.19 | 19.31 | 66% | none |
| 4 (100%) | frankenphp | 14,335 | 11,217 | 3.98 | 20.27 | 30.09 | 62% | none |

| Busy loops | pam ÷ frankenphp req/s, per round | median | load (1 min) per round |
|---:|---|---:|---|
| 0 | 1.70×, 1.76×, 1.99× | 1.76× | 5.9, 21.1, 21.2 |
| 1 | 1.65×, 2.65×, 2.47× | 2.47× | 7.5, 24.0, 19.9 |
| 2 | 1.72×, 1.25×, 1.79× | 1.72× | 14.4, 24.4, 19.6 |
| 4 | 1.57×, 2.31×, 1.83× | 1.83× | 25.0, 23.6, 17.9 |

PAM keeps a larger share of its idle req/s than FrankenPHP at every level, and with loops running its median p99 stays at or below FrankenPHP's. The one round where PAM served fewer requests (0.66×, first round with no loops) came with load from outside the test.
