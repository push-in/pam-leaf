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
- Before the first round, the script reads the PHP settings of a live worker of each runtime (the app's `/settings` route, not timed), writes them to the `.env` file and stops if the OPcache and JIT settings differ between runtimes or the JIT is off.
- Before timing a route, the script checks that it answers `200` with `application/json`, and the same body as the other runtimes. A misrouted server answers fast too.
- Memory is the PSS (proportional set size) of every process the server runs, read right after each route. Pages that workers share are counted once.
- Rounds alternate the runtimes (A B C, A B C, ...) so that a busy moment of the machine does not land on one of them only. The tables show the median of the rounds (`ROUNDS`, 3 by default).

Rerun it:

```sh
PHP_FPM_BIN=/path/to/php-fpm NGINX_BIN=/path/to/nginx FRANKENPHP_BIN=/path/to/frankenphp \
    benchmarks/run.sh
```

A runtime without a binary is skipped. `benchmarks/results/` keeps the raw CSV and the machine details of every run.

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
