# PAM Leaf

Serve a [Leaf PHP](https://leafphp.dev) application from [PAM](https://pamphp.com) workers. Each worker boots the application once and keeps routes, middleware, configuration and loaded classes in memory between requests. Leaf's own worker mode keeps every request apart.

```
HTTP → PAM (C runtime, multi-worker cluster) → pam-leaf worker → Leaf app (booted once per worker)
```

## Status

pam-leaf drives Leaf through `App::handleWorkerRequest()` and `App::finishWorkerRequest()`. The patch that adds them has been proposed to `leafsphp/leaf`. **No leafs/leaf release has them yet.** Until one does, pam-leaf refuses to start and explains why. It never falls back to a mode that could share one visitor's state with the next.

Leaf 5.2.0 only runs its worker mode under FrankenPHP. PAM loads the project's Composer autoloader before the worker script. At that point Leaf decides `LEAF_WORKER` is false, so modules such as `leafs/auth` never register their per-request resets, and a signed-in user would carry over to the next request in the same worker.

The tests and CI apply that patch (`tests/tools/leaf-worker-runtimes.patch`) to Leaf 5.2.0.

## Requirements

- PAM 2.2.29 or newer on Linux or macOS. CI runs 2.2.29 and 2.2.42.
- PHP 8.2 or newer for Composer and `vendor/bin/pam-leaf`. The workers run PAM's own PHP.
- `leafs/leaf` with `App::handleWorkerRequest()`, and `leafs/http` 5.1 or newer.

## Quick start

In a Leaf project whose `index.php` ends with `app()->run()`:

```sh
composer require pushinbr/pam-leaf
vendor/bin/pam-leaf start --workers 4 --port 8000
```

Without PHP on the host, `pam vendor/bin/pam-leaf start` runs the command with PAM's PHP.

The command runs a foreground `pam start` cluster and stops it on `Ctrl+C` or `SIGTERM`. `SIGHUP` to the PAM master replaces the workers without dropping requests. In a project PAM recognises (one with a `pam.json`), the command is also `pam leaf:start`.

| Option | Default | |
|---|---|---|
| `--workers N` | PAM's default | Worker processes |
| `--host HOST` | `127.0.0.1` | Listen address |
| `--port PORT` | `8000` | Listen port |
| `--entry FILE` | `index.php` | Entry script that ends with `app()->run()` |

Any other option goes to `pam start` unchanged, for example `--max-requests 1000` or `--admin-address 127.0.0.1:3010`. See `pam start --help`.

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

## Evaluated packages

| Package | Version | Licence | Decision |
|---|---|---|---|
| [`leafs/leaf`](https://packagist.org/packages/leafs/leaf) | 5.2.0 (16 Dec 2026) | MIT | Required. Maintained by the Leaf team. Its worker mode is FrankenPHP-only; pam-leaf needs the runtime-neutral entry points proposed upstream |
| [`leafs/http`](https://packagist.org/packages/leafs/http) | 5.1.0 | MIT | Required at 5.1 or newer: 5.0 has no `Http\Halt`, so `exit()` and `redirect()` end the worker |
| [`leafs/eien`](https://packagist.org/packages/leafs/eien) | 5.1.2 (17 Dec 2026) | MIT | Not used. It downloads and configures FrankenPHP and has no runtime abstraction to plug PAM into |

No Packagist, GitHub or npm package runs Leaf on PAM, RoadRunner or Swoole.

## Development

```sh
composer install
tests/tools/patch-leaf.sh          # until a leafs/leaf release has App::handleWorkerRequest()
tests/tools/fetch-pam-runtime.sh   # PAM's runtime classes, for PHPStan
composer verify                    # PHPStan and PHPUnit (the worker tests run under `pam`)
tests/tools/e2e.sh                 # a new Leaf app served over HTTP by pam-leaf
```

See [CONTRIBUTING.md](CONTRIBUTING.md) and [SECURITY.md](SECURITY.md).

## License

Apache-2.0. See [LICENSE](LICENSE).
