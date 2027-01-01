# Changelog

All notable changes to PAM Leaf will be documented here.

## Unreleased

### Added

- `benchmarks/run.sh` and `benchmarks/contention.sh` run on macOS with its
  own bash 3.2: nothing is pinned (macOS has no per-process CPU affinity),
  memory is the RSS of the server's processes, and the `.env` file says so.
  A manual `Contention benchmark (macOS)` workflow runs `contention.sh` on a
  GitHub macOS arm64 runner with pinned pam and FrankenPHP releases.

## 0.1.1 - 2026-12-30

### Added

- `benchmarks/run.sh`: serves one Leaf application with pam-leaf, FrankenPHP's
  worker mode and nginx + PHP-FPM, and reports req/s, p50 and p99 latency and
  memory (PSS of the whole server). Results and method in
  `benchmarks/README.md`, now with a FrankenPHP 1.14.2 worker-mode column.
  The script stops if two runtimes answer a route with different bodies.
  PHP-FPM and FrankenPHP get the OPcache and JIT settings `pam start` gives
  its workers (tracing JIT, no timestamp checks); the first published run gave
  them no JIT, so its ratios mixed runtimes with and without it. The script
  now reads the settings of a live worker of each runtime, records them and
  stops if they differ, and stops the servers on Ctrl-C or SIGTERM.
- `benchmarks/contention.sh`: times the runtimes while busy loops compete
  for the server's cores (0% to 200% of them), and reports how much of its
  idle req/s each runtime keeps. `run.sh` takes `HOGS` and `ROUTES` for it.

### Changed

- README: `pam leaf:start` needs a `pam.json` with `"type": 5` in the Leaf
  project, because PAM does not recognise a Leaf project on its own. The
  README now shows that file; it used to say any `pam.json` was enough, and
  with `{}` or a manifest without `type` the command failed with `PAM-E001`.
- Routes can wait on PAM async APIs (`Pam\Async\delay()`, `Pam\Http\Client`)
  with PAM 2.2.43 or newer, which keeps the request's output buffers across
  the wait; pam-leaf already sent the body as written on such a PAM. The
  README's "Known limitations" and the `500` log line now name PAM 2.2.43 as
  the fix instead of calling the limitation unfixed.
- Benchmark: FrankenPHP now runs with the worker inside `php_server` and
  `match *` (`benchmarks/conf/Caddyfile`), the setup its performance docs show
  for an app served by one worker script. The previous `try_files index.php`
  setup opened the script file on every request and made FrankenPHP look
  slower than it is. README and `benchmarks/README.md` carry the new run
  (20261226T155313Z): pam-leaf ÷ FrankenPHP is 1.25× to 3.1× round by round,
  down from 1.6× to 3.7×.

## 0.1.0 - 2026-12-21

### Added

- `vendor/bin/pam-leaf start` (`pam leaf:start` in PAM projects): serves a
  Leaf application from a foreground `pam start` cluster in Leaf's worker mode,
  with `--workers`, `--host`, `--port` and `--entry`. Other options go to
  `pam start` unchanged. The command hands its process to PAM, so a
  `SIGTERM` to it stops the cluster; on a PHP without `pcntl` it refuses to
  start instead of running PAM as a child that a `SIGTERM` would leave
  serving.
- `Pam\Leaf\Worker`: boots the entry script once per worker and serves each
  request through `App::handleWorkerRequest()` and `App::finishWorkerRequest()`.
  Refuses to start when Leaf is not in worker mode (`LEAF_WORKER` is not
  true) or does not have those entry points, so per-request resets such as
  the signed-in user of `leafs/auth` are never skipped.
- Keeps the response body in PAM's output buffer when Leaf's
  `Response::send()` closes every buffer outside the CLI: the body waits in a
  buffer `send()` may not flush. Labels a body without a `Content-Type` with
  PHP's `default_mimetype` and `default_charset`, as PHP-FPM does.
- Answers `500` and logs why when a response is written past PAM's output
  buffers, which is what happens to a route that waits on a PAM async API
  or ends every buffer itself (see "Known limitations" in the README),
  instead of an empty `200`. On a PAM that takes such output into the body,
  the body is sent as written, with no `500` added to it.
