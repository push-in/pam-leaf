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

Run of 24 December 2026 ([raw CSV](results/20261224T152330Z.csv), [machine details and settings](results/20261224T152330Z.env)): pam 2.2.43, FrankenPHP 1.14.2 (its static build, PHP 8.6.1, Caddy 2.11.9), PHP-FPM 8.5.14, nginx 1.30.9, Leaf 5.2.0, 4 workers, 5 rounds (`ROUNDS=5`). The machine is an Intel Core i7-1255U laptop chip (12 threads, Linux 7.0) that was running other jobs: its load average was 6.6 at the start. Treat the figures as ratios on one machine, not as absolute numbers.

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
| `/` | pam | 47,182 | 40,595–59,896 | 1.01 | 7.59 | 38.0 | 6 | none |
| `/users/42?fields=name,email` | pam | 36,012 | 28,432–43,648 | 1.35 | 7.69 | 44.9 | 6 | none |
| `/posts?page=3` | pam | 20,634 | 16,448–21,422 | 2.59 | 11.29 | 45.2 | 6 | none |
| `/` | frankenphp | 13,334 | 13,221–14,332 | 4.41 | 18.18 | 117.4 | 1 | none |
| `/users/42?fields=name,email` | frankenphp | 13,050 | 11,387–14,650 | 4.65 | 17.66 | 417.0 | 1 | none |
| `/posts?page=3` | frankenphp | 9,280 | 8,641–10,611 | 6.51 | 21.47 | 417.6 | 1 | none |
| `/` | fpm | 8,424 | 7,146–9,024 | 7.07 | 16.57 | 21.1 | 8 | none |
| `/users/42?fields=name,email` | fpm | 6,656 | 6,183–8,107 | 8.70 | 21.29 | 21.7 | 8 | none |
| `/posts?page=3` | fpm | 5,433 | 5,023–6,165 | 10.74 | 25.79 | 21.8 | 8 | none |

Ratios of req/s within each round (the script prints them):

| Route | pam-leaf ÷ FrankenPHP | pam-leaf ÷ PHP-FPM | FrankenPHP ÷ PHP-FPM |
|---|---|---|---|
| `/` | 2.97× to 4.49× (median 3.48×) | 5.01× to 8.38× (5.59×) | 1.47× to 1.88× (1.70×) |
| `/users/42` | 2.16× to 3.56× (3.16×) | 4.44× to 6.56× (4.97×) | 1.40× to 2.21× (1.96×) |
| `/posts` | 1.57× to 2.48× (2.23×) | 3.02× to 4.21× (3.36×) | 1.51× to 1.92× (1.82×) |

- **pam-leaf and FrankenPHP** both boot Leaf once per worker, and both run each request through the same Leaf method (`App::handleWorkerRequest()`, from FrankenPHP's own loop or from pam-leaf's). What differs is the server around PHP, and its fixed cost per request weighs most on the plain JSON route and least on `/posts`, where building and encoding 50 records takes a larger share. pam-leaf's p99 latency was lower than FrankenPHP's in 14 of the 15 route-rounds; in one (`/users/42`, round 3) it was 15.3 ms against 15.1 ms.
- **FrankenPHP and PHP-FPM:** FrankenPHP served 1.4× to 2.2× the requests of PHP-FPM, round by round.
- On every route, pam-leaf's slowest round served more requests per second than either other runtime's fastest round.
- **Memory:** PHP-FPM uses the least, about 21 MiB for 4 children and nginx, against 38 to 45 MiB for PAM's master, front and 4 workers (part of that is the 36 extra extensions in PAM's PHP, see above). FrankenPHP runs as one process of 117 MiB at the first route; under load it settles near 417 MiB and stays there (4 separate passes of 8 s on `/posts` read 427, 428, 427 and 428 MiB), so it is not growing per request.
- FrankenPHP runs PHP 8.6.1, the PHP of its official static build; the other two run PHP 8.5.14. No 8.5 build of FrankenPHP 1.14.2 was used. That build is linked against musl; FrankenPHP's [performance docs](https://frankenphp.dev/docs/performance/) say PHP is slower on musl and recommend a glibc build in production, so a glibc build may narrow the gap.
- The three servers answer each route with the same bytes: the script compares every body with the first runtime's and stops if one differs.

Earlier runs, [`results/20261224T012809Z.csv`](results/20261224T012809Z.csv) (without FrankenPHP) and [`results/20261224T134603Z.csv`](results/20261224T134603Z.csv), gave PHP-FPM and FrankenPHP OPcache without the JIT and with timestamp checks, while `pam start` turns the JIT on in its workers. They are kept as raw data but do not compare like for like.
