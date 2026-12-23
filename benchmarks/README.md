# Benchmark

`run.sh` serves one Leaf application, [`app/index.php`](app/index.php), with each runtime below and loads every route with [wrk](https://github.com/wg/wrk).

| Runtime | How the app runs |
|---|---|
| pam-leaf | `pam vendor/bin/pam-leaf start --workers 4`, PAM's own PHP 8.5 |
| FrankenPHP | worker mode, 4 workers and 4 threads ([`conf/Caddyfile`](conf/Caddyfile)) |
| nginx + PHP-FPM | `pm = static` with 4 children over a Unix socket ([`conf/`](conf)), PHP 8.5 built from php.net |

All of them run the same `vendor/` directory: Leaf 5.2.0 with the worker-runtime patch pam-leaf needs (it does not touch the classic request cycle PHP-FPM uses). PHP-FPM gets the PHP settings PAM's embedded PHP reports, OPcache on and JIT off ([`conf/php.ini`](conf/php.ini)).

The PHP-FPM build carries only the extensions Leaf needs (20). PAM's PHP loads 56 (`intl`, `gd`, `curl`, PDO drivers and so on), so its memory figure includes extensions this app never uses.

## Method

- The server runs on CPUs `0-3` and wrk on `4-5` (`taskset`), so they never share a core.
- Each route gets 5 s of warm-up, then `wrk -t2 -c64 -d20s --latency`.
- Before timing a route, the script checks that it answers `200` with `application/json`. A misrouted server answers fast too.
- Memory is the PSS (proportional set size) of every process the server runs, read right after each route. Pages that workers share are counted once.
- Rounds alternate the runtimes (A B C, A B C, A B C) so that a busy moment of the machine does not land on one of them only. The tables show the median of 3 rounds.

Rerun it:

```sh
PHP_FPM_BIN=/path/to/php-fpm NGINX_BIN=/path/to/nginx FRANKENPHP_BIN=/path/to/frankenphp \
    benchmarks/run.sh
```

A runtime without a binary is skipped. `benchmarks/results/` keeps the raw CSV and the machine details of every run.

## Results

Run of 23 December 2026 ([raw CSV](results/20261223T223956Z.csv), [machine details](results/20261223T223956Z.env)): pam 2.2.42, PHP-FPM 8.5.14, nginx 1.30.9, Leaf 5.2.0, 4 workers. The machine is an Intel Core i7-1255U laptop chip (12 threads, Linux 7.0) that was running other jobs: its load average went from 9 to 19 during the run. Treat the figures as ratios on one machine, not as absolute numbers.

| Route | Runtime | req/s (median) | req/s (min–max) | p50 ms | p99 ms | memory MiB (PSS) | processes | errors |
|---|---|---:|---:|---:|---:|---:|---:|---|
| `/` | pam | 56,422 | 46,404–59,060 | 0.82 | 5.92 | 33.7 | 6 | none |
| `/users/42?fields=name,email` | pam | 37,155 | 29,859–39,016 | 1.34 | 7.16 | 40.7 | 6 | none |
| `/posts?page=3` | pam | 18,389 | 15,002–18,797 | 3.00 | 10.12 | 40.9 | 6 | none |
| `/` | fpm | 7,846 | 5,857–9,294 | 7.25 | 20.54 | 19.8 | 8 | none |
| `/users/42?fields=name,email` | fpm | 7,246 | 3,474–8,134 | 7.97 | 19.99 | 20.5 | 8 | none |
| `/posts?page=3` | fpm | 6,299 | 6,194–6,860 | 9.16 | 22.80 | 20.2 | 8 | none |

- On every route, pam-leaf's slowest round served more requests per second than PHP-FPM's fastest round.
- The gap is widest on the plain JSON route (about 7×), where PHP-FPM spends most of each request booting Leaf, and narrowest on `/posts` (about 3×), where building and encoding 50 records per request dominates.
- PHP-FPM uses less memory here: about 20 MiB for 4 children and nginx, against about 41 MiB for PAM's master, front and 4 workers. Part of the difference comes from the 36 extra extensions in PAM's PHP (see above).

FrankenPHP is not in this run yet. The script and [`conf/Caddyfile`](conf/Caddyfile) are ready for it, and its column will be added from a run on the same machine.
