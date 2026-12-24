# Benchmark

`run.sh` serves one Leaf application, [`app/index.php`](app/index.php), with each runtime below and loads every route with [wrk](https://github.com/wg/wrk).

| Runtime | How the app runs |
|---|---|
| pam-leaf | `pam vendor/bin/pam-leaf start --workers 4`, PAM's own PHP 8.5 |
| FrankenPHP | worker mode with 4 workers ([`conf/Caddyfile`](conf/Caddyfile)), Leaf's own FrankenPHP loop; `php_server` with the file server off and `try_files index.php`, so no request pays for a file lookup, as its [performance docs](https://frankenphp.dev/docs/performance/) advise; its official static build, linked against musl (see below), PHP 8.6.1. FrankenPHP raises the thread count to 8 (its log: `total_threads 8, worker_threads 4`), and the 4 workers serve every request |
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

Run of 24 December 2026 ([raw CSV](results/20261224T174721Z.csv), [machine details and settings](results/20261224T174721Z.env)): pam 2.2.43, FrankenPHP 1.14.2 (its static build, PHP 8.6.1, Caddy 2.11.9), PHP-FPM 8.5.14, nginx 1.30.9, Leaf 5.2.0, 4 workers, 5 rounds (`ROUNDS=5`). The machine is an Intel Core i7-1255U laptop chip (12 threads, Linux 7.0) that was running other jobs: its load average was 17.2 at the start. Treat the figures as ratios on one machine, not as absolute numbers.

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
| `/` | pam | 56,605 | 42,765–62,288 | 0.92 | 5.20 | 37.8 | 6 | none |
| `/users/42?fields=name,email` | pam | 40,384 | 27,606–41,309 | 1.11 | 6.88 | 44.7 | 6 | none |
| `/posts?page=3` | pam | 22,215 | 18,043–23,529 | 2.49 | 7.78 | 44.9 | 6 | none |
| `/` | frankenphp | 18,344 | 16,667–18,452 | 3.29 | 13.22 | 123.2 | 1 | none |
| `/users/42?fields=name,email` | frankenphp | 14,969 | 13,398–16,216 | 4.04 | 15.11 | 422.2 | 1 | none |
| `/posts?page=3` | frankenphp | 11,217 | 9,850–12,406 | 5.42 | 17.08 | 423.6 | 1 | none |
| `/` | fpm | 8,737 | 7,920–9,643 | 6.43 | 17.27 | 21.1 | 8 | none |
| `/users/42?fields=name,email` | fpm | 7,786 | 6,288–8,969 | 7.35 | 19.48 | 21.7 | 8 | none |
| `/posts?page=3` | fpm | 6,277 | 4,897–6,889 | 9.06 | 24.53 | 21.8 | 8 | none |

Ratios of req/s within each round (the script prints them):

| Route | pam-leaf ÷ FrankenPHP | pam-leaf ÷ PHP-FPM | FrankenPHP ÷ PHP-FPM |
|---|---|---|---|
| `/` | 2.33× to 3.68× (median 3.21×) | 5.40× to 7.10× (6.46×) | 1.91× to 2.32× (1.93×) |
| `/users/42` | 2.06× to 2.84× (2.67×) | 3.55× to 6.42× (4.85×) | 1.71× to 2.40× (1.81×) |
| `/posts` | 1.59× to 2.26× (2.10×) | 2.80× to 4.80× (3.30×) | 1.47× to 2.29× (1.88×) |

- **pam-leaf and FrankenPHP** both boot Leaf once per worker, and both run each request through the same Leaf method (`App::handleWorkerRequest()`, from FrankenPHP's own loop or from pam-leaf's). What differs is the server around PHP, and its fixed cost per request weighs most on the plain JSON route and least on `/posts`, where building and encoding 50 records takes a larger share. pam-leaf's p99 latency was lower than FrankenPHP's in 14 of the 15 route-rounds; in one (`/posts`, round 2) it was 16.9 ms against 15.8 ms.
- **The Caddyfile matters:** an earlier version served the app with a bare `php_server`, which looks up the request path on disk before it falls back to `index.php`. With the file server off and `try_files index.php`, FrankenPHP served more requests on every route (median 13,334 → 18,344 req/s on `/`, 9,280 → 11,217 on `/posts`, from [`results/20261224T152330Z.csv`](results/20261224T152330Z.csv) to this run), and the pam-leaf ÷ FrankenPHP median fell from 3.48× to 3.21× on `/` and from 2.23× to 2.10× on `/posts`. The two runs had different background load, so read only the direction; short paired runs (the two Caddyfiles alternating, pam-leaf as control) pointed the same way.
- **FrankenPHP and PHP-FPM:** FrankenPHP served 1.5× to 2.4× the requests of PHP-FPM, round by round.
- On every route, pam-leaf's slowest round served more requests per second than either other runtime's fastest round.
- **Memory:** PHP-FPM uses the least, about 21 MiB for 4 children and nginx, against 38 to 45 MiB for PAM's master, front and 4 workers (part of that is the 36 extra extensions in PAM's PHP, see above). FrankenPHP runs as one process of about 120 MiB at the first route; under load it settles near 420 MiB and stays there (421 to 424 MiB in every later route-round of this run), so it is not growing per request.
- FrankenPHP runs PHP 8.6.1, the PHP of its official static build; the other two run PHP 8.5.14. No 8.5 build of FrankenPHP 1.14.2 was used. That build is linked against musl; FrankenPHP's [performance docs](https://frankenphp.dev/docs/performance/) say PHP is slower on musl and recommend a glibc build in production, so a glibc build may narrow the gap.
- The three servers answer each route with the same bytes: the script compares every body with the first runtime's and stops if one differs.

Earlier runs, [`results/20261224T012809Z.csv`](results/20261224T012809Z.csv) (without FrankenPHP) and [`results/20261224T134603Z.csv`](results/20261224T134603Z.csv), gave PHP-FPM and FrankenPHP OPcache without the JIT and with timestamp checks, while `pam start` turns the JIT on in its workers. They are kept as raw data but do not compare like for like. [`results/20261224T152330Z.csv`](results/20261224T152330Z.csv) had the same settings as this run but the bare `php_server` Caddyfile described above.
