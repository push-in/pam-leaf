# PAM Leaf

Serve a [Leaf PHP](https://leafphp.dev) application from [PAM](https://pamphp.com) workers. Each worker boots the application once and keeps routes, middleware, configuration and loaded classes in memory between requests. Leaf's own worker mode keeps every request apart.

```
HTTP → PAM (C runtime, multi-worker cluster) → pam-leaf worker → Leaf app (booted once per worker)
```

## Status

pam-leaf drives Leaf through `App::handleWorkerRequest()` and `App::finishWorkerRequest()`. The patch that adds them has been proposed to `leafsphp/leaf`. **No leafs/leaf release has them yet.** Until one does, pam-leaf refuses to start and explains why. It never falls back to a mode that could share one visitor's state with the next.

Leaf 5.2.0 only runs its worker mode under FrankenPHP. PAM loads the project's Composer autoloader before the worker script. At that point Leaf decides `LEAF_WORKER` is false, so modules such as `leafs/auth` never register their per-request resets, and a signed-in user would carry over to the next request in the same worker.

The tests and CI apply that patch (`tests/tools/leaf-worker-runtimes.patch`) to Leaf 5.2.0. It also makes Leaf work out the session cookie's `Secure` flag for each request rather than once at boot.

A second patch, for `leafs/session` 5.2.0 (`tests/tools/leaf-session-worker-reset.patch`), has been proposed to `leafsphp/session`. Without it, a visitor whose request calls `Session::close()` finds their session empty on every later request to the same worker. This happens under FrankenPHP too.

## Requirements

- PAM 2.2.29 or newer on Linux or macOS. CI runs 2.2.29 and 2.2.43.
- PHP 8.2 or newer for Composer, and with the `pcntl` extension for `vendor/bin/pam-leaf`. The workers run PAM's own PHP.
- `leafs/leaf` with `App::handleWorkerRequest()`, and `leafs/http` 5.1 or newer.

## Quick start

In a Leaf project whose `index.php` ends with `app()->run()`:

```sh
composer require pushinbr/pam-leaf
vendor/bin/pam-leaf start --workers 4 --port 8000
```

Without PHP on the host, `pam vendor/bin/pam-leaf start` runs the command with PAM's PHP.

The command becomes a foreground `pam start` cluster (it hands its process to PAM with `pcntl_exec()`), so `Ctrl+C` or a `SIGTERM` to its PID stops every worker. Without `pcntl`, it refuses to start rather than leave PAM serving after a `SIGTERM`; `pam vendor/bin/pam-leaf start` runs it on PAM's PHP, which has `pcntl`. `SIGHUP` to the PAM master replaces the workers without dropping requests.

| Option | Default | |
|---|---|---|
| `--workers N` | PAM's default | Worker processes |
| `--host HOST` | `127.0.0.1` | Listen address |
| `--port PORT` | `8000` | Listen port |
| `--entry FILE` | `index.php` | Entry script that ends with `app()->run()` |

Any other option goes to `pam start` unchanged, for example `--max-requests 1000` or `--admin-address 127.0.0.1:3010`. See `pam start --help`.

The package also registers the command as `pam leaf:start`. PAM lists package commands only inside a PAM project, and it does not recognise a Leaf project on its own yet, so add a `pam.json` with `type` 5 (a plain [PAM Runtime project](https://pamphp.com/reference/configuration/#pamjson)) next to `composer.json`:

```json
{
    "$schema": "https://pamphp.com/schemas/pam.schema.json",
    "name": "my-leaf-app",
    "schema": 1,
    "type": 5,
    "version": "0.1.0"
}
```

`pam leaf:start --workers 4 --port 8000` then runs `vendor/bin/pam-leaf start --workers 4 --port 8000`.

## Production

```sh
APP_ENV=production vendor/bin/pam-leaf start --workers 4 --port 8000
```

- **Set `APP_ENV=production`.** Without it, Leaf runs in development mode with `debug` on, and its error page shows visitors the exception, file paths and the stack trace.
- **Behind a TLS proxy, make the session cookie `Secure` yourself.** Leaf marks the cookie `Secure` when the request came over HTTPS, and only PAM's own TLS sets `HTTPS`: a request forwarded with `X-Forwarded-Proto: https` still looks like plain HTTP to Leaf. Configure it at boot, before `app()->run()`:

  ```php
  app()->config('session.cookie', ['secure' => true, 'httponly' => true, 'samesite' => 'lax']);
  ```

  With `leafs/auth` session auth, set `secure` in its `session.cookie` option too.
- Keep `--host 127.0.0.1` (the default) behind a proxy on the same machine.

## How it works

`vendor/bin/pam-leaf start` sets `LEAF_WORKER=1` and starts `pam start bin/pam-leaf-worker.php`. Leaf reads that variable once, while Composer loads its helpers. Each worker then:

1. runs the entry script once. Its `app()->run()` finds no request, puts Leaf in worker mode and returns. Anything the script prints at this point is discarded;
2. for each request PAM hands over, calls `App::handleWorkerRequest()`. Leaf creates new request, response and headers objects, runs every reset registered with `app()->onWorkerRequest()` and dispatches the route;
3. calls `App::finishWorkerRequest()`. This closes the session and runs the releases from `app()->afterWorkerRequest()` and the work queued with `app()->defer()`.

`exit()` and `redirect()` end the request, not the worker, and an uncaught exception gets Leaf's error page. A worker serves one request at a time, because Leaf keeps the current request in static state. Use `--workers` for concurrency.

## Writing code that runs in a worker

The rules are the same as for Leaf under FrankenPHP:

- State kept in static properties or globals outlives the request. Reset it with `app()->onWorkerRequest(fn () => ...)`. Leaf's modules do this for their own state.
- **Deferred work runs before PAM writes the response, not after.** PAM sends the response once the worker's handler returns, so `app()->defer()` adds its time to the request. Keep it short, or move slow work to a queue.
- A body echoed without a `Content-Type` gets PHP's `default_mimetype` and `default_charset` (`text/html; charset=UTF-8`), as under PHP-FPM.

## Performance

The same Leaf application, 4 workers, on one machine, with the same OPcache and JIT settings in all three runtimes (those of a `pam start` worker: tracing JIT, no timestamp checks), and FrankenPHP set up as its performance docs advise for a worker-only app (the worker inside `php_server` with `match *`, no file server; [method, raw data, the settings read from each runtime and how to rerun it](benchmarks/README.md)):

| Route | pam-leaf | FrankenPHP worker mode | nginx + PHP-FPM | p99: pam-leaf / FrankenPHP / PHP-FPM |
|---|---:|---:|---:|---:|
| JSON `{"hello":"world"}` | 65,292 req/s | 26,415 req/s | 11,025 req/s | 3.6 / 8.1 / 15.0 ms |
| Route and query parameters | 43,368 req/s | 20,519 req/s | 8,537 req/s | 4.6 / 9.7 / 14.2 ms |
| 50 records per request | 22,424 req/s | 14,024 req/s | 6,774 req/s | 6.4 / 12.0 / 15.1 ms |

Medians of 5 rounds on a laptop chip (Intel i7-1255U) that was running other jobs, so read them as ratios on one machine. Round by round, pam-leaf served 1.8× to 3.1× the requests per second of FrankenPHP's worker mode on the JSON route, 1.4× to 2.3× with route and query parameters, and 1.25× to 1.75× with 50 records; against PHP-FPM, 4.7× to 7.2×, 3.1× to 6.2× and 2.4× to 3.7×. pam-leaf and FrankenPHP run each request through the same Leaf code, so the difference between them is the server's own cost per request, which weighs less as a route does more work. Memory goes the other way: about 21 MiB for nginx and PHP-FPM, 45 MiB for PAM, and 130 to 430 MiB for FrankenPHP's single process under load. FrankenPHP ran PHP 8.6.1 (its official static build, which is linked against musl; FrankenPHP's docs recommend a glibc build for production); the others PHP 8.5.14.

## Known limitations

- **With PAM before 2.2.43, a route cannot wait on a PAM async API** (`Pam\Async\delay()`, `Pam\Http\Client`, anything that suspends the request). While the request is suspended, those PAM releases take away the output buffers opened by PHP code, pam-leaf's included, and Leaf's `send()` then writes the body past PAM. The response is lost. pam-leaf answers `500 Internal Server Error` and logs `pam-leaf: the response of GET /… was written past PAM's output buffers`. It never answers an empty `200`. The body itself shows up in the worker's output. Blocking calls work: `curl_exec()`, `file_get_contents()`, PDO, `usleep()`. The same happens to a route that ends every output buffer itself before writing (`while (ob_get_level() > 0) ob_end_clean();`, as some download code does). PAM 2.2.43 keeps those buffers across the suspension and takes output written past them into the body; pam-leaf detects it and sends the body as written, so both cases work there.
- `HEAD` requests only match routes registered for `HEAD`, as with Leaf under PHP-FPM.

## Evaluated packages

| Package | Version | Licence | Decision |
|---|---|---|---|
| [`leafs/leaf`](https://packagist.org/packages/leafs/leaf) | 5.2.0 (16 Dec 2026) | MIT | Required. Maintained by the Leaf team. Its worker mode is FrankenPHP-only; pam-leaf needs the runtime-neutral entry points proposed upstream |
| [`leafs/http`](https://packagist.org/packages/leafs/http) | 5.1.0 | MIT | Required at 5.1 or newer: 5.0 has no `Http\Halt`, so `exit()` and `redirect()` end the worker |
| [`leafs/session`](https://packagist.org/packages/leafs/session) | 5.2.0 | MIT | Development only: the tests check that sessions work in a worker (Leaf team) |
| [`leafs/eien`](https://packagist.org/packages/leafs/eien) | 5.1.2 (17 Dec 2026) | MIT | Not used. It downloads and configures FrankenPHP and has no runtime abstraction to plug PAM into |

No Packagist, GitHub or npm package runs Leaf on PAM, RoadRunner or Swoole.

## Development

```sh
composer install
tests/tools/patch-leaf.sh          # until leafs/leaf and leafs/session releases ship the patches
tests/tools/fetch-pam-runtime.sh   # PAM's runtime classes, for PHPStan
composer verify                    # PHPStan and PHPUnit (the worker tests run under `pam`)
tests/tools/e2e.sh                 # a new Leaf app served over HTTP by pam-leaf
```

See [CONTRIBUTING.md](CONTRIBUTING.md) and [SECURITY.md](SECURITY.md).

## License

Apache-2.0. See [LICENSE](LICENSE).
