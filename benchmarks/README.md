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
- Rounds alternate the runtimes (A B C, A B C, ...) so that a busy moment of the machine does not land on one of them only. The tables show the median of the rounds (`ROUNDS`, 3 by default).

Rerun it:

```sh
PHP_FPM_BIN=/path/to/php-fpm NGINX_BIN=/path/to/nginx FRANKENPHP_BIN=/path/to/frankenphp \
    benchmarks/run.sh
```

A runtime without a binary is skipped. `benchmarks/results/` keeps the raw CSV and the machine details of every run.

## Results

Run of 24 December 2026 ([raw CSV](results/20261224T012809Z.csv), [machine details](results/20261224T012809Z.env)): pam 2.2.43, PHP-FPM 8.5.14, nginx 1.30.9, Leaf 5.2.0, 4 workers, 5 rounds (`ROUNDS=5`). The machine is an Intel Core i7-1255U laptop chip (12 threads, Linux 7.0) that was running other jobs: its load average was 2 at the start and reached 16 during the run. Treat the figures as ratios on one machine, not as absolute numbers.

| Route | Runtime | req/s (median) | req/s (min–max) | p50 ms | p99 ms | memory MiB (PSS) | processes | errors |
|---|---|---:|---:|---:|---:|---:|---:|---|
| `/` | pam | 61,779 | 46,657–64,448 | 0.81 | 4.80 | 37.8 | 6 | none |
| `/users/42?fields=name,email` | pam | 39,931 | 30,147–42,231 | 1.36 | 6.95 | 45.0 | 6 | none |
| `/posts?page=3` | pam | 21,953 | 18,034–22,184 | 2.57 | 8.38 | 45.3 | 6 | none |
| `/` | fpm | 9,072 | 8,763–10,217 | 6.06 | 18.09 | 19.3 | 8 | none |
| `/users/42?fields=name,email` | fpm | 7,929 | 5,940–8,565 | 7.02 | 19.82 | 19.9 | 8 | none |
| `/posts?page=3` | fpm | 6,718 | 6,149–6,876 | 8.45 | 20.25 | 20.0 | 8 | none |

- On every route, pam-leaf's slowest round served more requests per second than PHP-FPM's fastest round.
- The ratio between the two moves with the load of the machine. Comparing the runtimes within each round, pam-leaf served 4.8× to 7.4× the requests of PHP-FPM on the plain JSON route, where PHP-FPM spends most of each request booting Leaf; 3.5× to 7.1× on `/users/42`; and 2.8× to 3.6× on `/posts`, where building and encoding 50 records per request dominates.
- PHP-FPM uses less memory here: about 20 MiB for 4 children and nginx, against 38 to 45 MiB for PAM's master, front and 4 workers. Part of the difference comes from the 36 extra extensions in PAM's PHP (see above).
- Both servers answer with the same bytes: nginx passes the request's `User-Agent` to PHP-FPM, which `/users/42` echoes.

FrankenPHP is not in this run yet. The script and [`conf/Caddyfile`](conf/Caddyfile) are ready for it, and its column will be added from a run on the same machine.
