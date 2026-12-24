# Benchmark

`run.sh` serves one Leaf application, [`app/index.php`](app/index.php), with each runtime below and loads every route with [wrk](https://github.com/wg/wrk).

| Runtime | How the app runs |
|---|---|
| pam-leaf | `pam vendor/bin/pam-leaf start --workers 4`, PAM's own PHP 8.5 |
| FrankenPHP | worker mode with 4 workers ([`conf/Caddyfile`](conf/Caddyfile)), Leaf's own FrankenPHP loop; its official static build, PHP 8.6.1. FrankenPHP raises the thread count to 8 (its log: `total_threads 8, worker_threads 4`), and the 4 workers serve every request |
| nginx + PHP-FPM | `pm = static` with 4 children over a Unix socket ([`conf/`](conf)), PHP 8.5 built from php.net |

All of them run the same `vendor/` directory: Leaf 5.2.0 with the worker-runtime patch pam-leaf needs (it does not touch the classic request cycle PHP-FPM uses). PHP-FPM gets the PHP settings PAM's embedded PHP reports, OPcache on and JIT off ([`conf/php.ini`](conf/php.ini)).

The PHP-FPM build carries only the extensions Leaf needs (20). PAM's PHP loads 56 (`intl`, `gd`, `curl`, PDO drivers and so on), so its memory figure includes extensions this app never uses.

## Method

- The server runs on CPUs `0-3` and wrk on `4-5` (`taskset`), so they never share a core.
- Each route gets 5 s of warm-up, then `wrk -t2 -c64 -d20s --latency`.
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

Run of 24 December 2026 ([raw CSV](results/20261224T134603Z.csv), [machine details](results/20261224T134603Z.env)): pam 2.2.43, FrankenPHP 1.14.2 (its static build, PHP 8.6.1, Caddy 2.11.9), PHP-FPM 8.5.14, nginx 1.30.9, Leaf 5.2.0, 4 workers, 5 rounds (`ROUNDS=5`). The machine is an Intel Core i7-1255U laptop chip (12 threads, Linux 7.0) that was running other jobs: its load average was 29 at the start. Treat the figures as ratios on one machine, not as absolute numbers.

| Route | Runtime | req/s (median) | req/s (min–max) | p50 ms | p99 ms | memory MiB (PSS) | processes | errors |
|---|---|---:|---:|---:|---:|---:|---:|---|
| `/` | pam | 52,053 | 41,908–62,354 | 0.96 | 8.51 | 37.8 | 6 | none |
| `/users/42?fields=name,email` | pam | 42,297 | 27,105–43,028 | 1.25 | 9.15 | 44.9 | 6 | none |
| `/posts?page=3` | pam | 20,981 | 15,721–22,603 | 2.52 | 11.00 | 45.1 | 6 | none |
| `/` | frankenphp | 15,676 | 12,536–17,026 | 3.86 | 15.85 | 119.2 | 1 | none |
| `/users/42?fields=name,email` | frankenphp | 12,739 | 11,883–13,810 | 4.77 | 17.23 | 414.2 | 1 | none |
| `/posts?page=3` | frankenphp | 9,817 | 9,144–10,847 | 6.20 | 20.12 | 414.7 | 1 | none |
| `/` | fpm | 8,977 | 8,098–10,418 | 6.31 | 18.45 | 19.2 | 8 | none |
| `/users/42?fields=name,email` | fpm | 7,547 | 5,636–9,112 | 7.49 | 18.99 | 19.7 | 8 | none |
| `/posts?page=3` | fpm | 5,418 | 4,151–7,354 | 10.77 | 26.23 | 19.9 | 8 | none |

- **pam-leaf and FrankenPHP** both boot Leaf once per worker. Comparing them within each round, pam-leaf served 2.7× to 4.4× the requests per second of FrankenPHP on the plain JSON route, 2.1× to 3.4× on `/users/42` and 1.6× to 2.5× on `/posts`, where building and encoding 50 records per request takes a larger share. FrankenPHP's p99 latency was higher than pam-leaf's on every route in every round.
- **FrankenPHP and PHP-FPM:** FrankenPHP served 1.2× to 2.6× the requests of PHP-FPM, round by round, on all three routes.
- **pam-leaf and PHP-FPM:** 4.0× to 6.9× on the JSON route, 3.6× to 7.5× on `/users/42` and 2.5× to 5.4× on `/posts`. On every route, pam-leaf's slowest round served more requests per second than either other runtime's fastest round.
- **Memory:** PHP-FPM uses the least, about 20 MiB for 4 children and nginx, against 38 to 45 MiB for PAM's master, front and 4 workers (part of that is the 36 extra extensions in PAM's PHP, see above). FrankenPHP runs as one process of 119 MiB at the first route. Under load it settles near 415 MiB and stays there: a separate check of 4 passes of 8 s on `/posts` read 427, 428, 427 and 428 MiB, so it is not growing per request.
- FrankenPHP runs PHP 8.6.1, the PHP of its official static build; the other two run PHP 8.5. It gets the same PHP settings as PHP-FPM through `php_ini` in [`conf/Caddyfile`](conf/Caddyfile).
- The three servers answer each route with the same bytes: the script compares every body with the first runtime's and stops if one differs.

The previous run, without FrankenPHP and on a less loaded machine, is kept in [`results/20261224T012809Z.csv`](results/20261224T012809Z.csv).
