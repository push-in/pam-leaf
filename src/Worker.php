<?php

declare(strict_types=1);

namespace Pam\Leaf;

use Leaf\App;
use Leaf\Config;

/**
 * Serves a Leaf application from a PAM worker.
 *
 * Leaf boots once per worker (routes, middleware, config and modules stay in
 * memory) and PAM hands each request to handle(). Leaf's worker mode does the
 * per-request work: fresh request, response and headers objects, the resets
 * modules register with onWorkerRequest() (the signed-in user of leafs/auth,
 * for one), and the releases and deferred work at the end.
 */
final class Worker
{
    private const BUFFER = self::class.'::collect';

    /**
     * The buffer a PAM runtime that takes output written below level 0 into
     * the body (rather than the worker's stdout) keeps around each request.
     */
    private const PAM_CAPTURE = 'Pam\\Internal\\Runtime::captureOutput';

    private static bool $booted = false;

    /**
     * Why this process cannot serve Leaf's worker mode, or null when it can.
     */
    public static function unsupportedReason(): ?string
    {
        // leafs/leaf 5.2.0 does not have them; the tests run with tests/tools/leaf-worker-runtimes.patch
        // @phpstan-ignore function.alreadyNarrowedType
        if (!\method_exists(App::class, 'handleWorkerRequest') || !\method_exists(App::class, 'finishWorkerRequest')) {
            return 'This leafs/leaf release cannot be driven by a worker runtime other than FrankenPHP: '
                .'pam-leaf needs App::handleWorkerRequest() and App::finishWorkerRequest().';
        }

        // Leaf defines it once, while Composer loads its helpers. When it is
        // false, modules set up a single request at boot instead of registering
        // their per-request resets, and state would leak between visitors.
        if (!\defined('LEAF_WORKER') || \LEAF_WORKER !== true) {
            return 'LEAF_WORKER is not true: start the workers with LEAF_WORKER=1 in the environment '
                .'(`vendor/bin/pam-leaf start` does it), so that Leaf runs in worker mode.';
        }

        return null;
    }

    /**
     * Runs the application's entry script once. Its app()->run() finds no
     * request at boot: Leaf registers the worker and returns.
     */
    public static function boot(string $entry): void
    {
        $reason = self::unsupportedReason();
        if ($reason !== null) {
            throw new \LogicException($reason);
        }

        if (self::$booted) {
            throw new \LogicException('The Leaf application is already booted in this worker.');
        }

        // The router reads the method and the path before anything else; at
        // boot there is no request, so it sees a bare GET /.
        $server = $_SERVER;
        $_SERVER['REQUEST_METHOD'] ??= 'GET';
        $_SERVER['REQUEST_URI'] ??= '/';
        $_SERVER['SCRIPT_NAME'] ??= '/index.php';

        $level = \ob_get_level();
        \ob_start();

        try {
            (static function (string $entry): void {
                require $entry;
            })($entry);
        } finally {
            // nothing written at boot belongs to a response
            while (\ob_get_level() > $level) {
                \ob_end_clean();
            }
            $_SERVER = $server;
        }

        // set by Leaf when app()->run() enters worker mode
        if (Config::getStatic('worker') !== true) {
            throw new \LogicException("{$entry} did not reach app()->run().");
        }

        self::$booted = true;
    }

    /**
     * Serves the request PAM has put in the superglobals. Output, headers
     * and the status code are written the way Leaf always writes them, and
     * PAM turns them into the response.
     */
    public static function handle(): void
    {
        if (!self::$booted) {
            throw new \LogicException('Boot the Leaf application before handling requests.');
        }

        // Leaf\Http\Response::send() closes the output buffers outside the
        // CLI, PAM's included, which would hand the body to the worker's
        // stdout. It stops at the first buffer it may not flush: this one,
        // which keeps the body until the request is over.
        $level = \ob_get_level();
        $captured = $level > 0 && (\ob_list_handlers()[$level - 1] ?? null) === self::PAM_CAPTURE;
        \ob_start(self::BUFFER, 0, \PHP_OUTPUT_HANDLER_CLEANABLE | \PHP_OUTPUT_HANDLER_REMOVABLE);

        try {
            try {
                App::handleWorkerRequest();
            } finally {
                // PAM writes the response when this handler returns, so the
                // releases and deferred work run before the response goes out.
                App::finishWorkerRequest();
            }
        } finally {
            self::respond($level, $captured);
        }
    }

    /**
     * Passes output through unchanged. A named handler, so that respond()
     * finds this buffer in ob_get_status().
     */
    public static function collect(string $output): string
    {
        return $output;
    }

    private static function respond(int $level, bool $captured): void
    {
        // buffers the app left open above this one belong to its body
        while (\ob_get_level() > $level + 1 && self::topBuffer() !== self::BUFFER && \ob_end_flush()) {
            // flushed into the buffer below
        }

        $body = \ob_get_level() === $level + 1 && self::topBuffer() === self::BUFFER ? (string) \ob_get_clean() : '';

        if (\ob_get_level() < $level && $captured) {
            // The app ended PAM's buffers too (a download that drops every
            // buffer first). This PAM takes what was written past them into
            // the body, and finds out on its own that its buffer is gone.
            if (!\headers_sent()) {
                self::defaultContentType();
            }

            return;
        }

        if (\ob_get_level() < $level) {
            // Something closed PAM's own buffers, and this PAM hands what was
            // written past them to the worker's stdout. The known cases: the
            // route waited on a PAM async API (Pam\Async, Pam\Http\Client),
            // which takes this buffer away while the request is suspended, and
            // Leaf's send() then closed the rest; or the app ended every
            // buffer itself. Answer with an error rather than an empty 200.
            while (\ob_get_level() < $level) {
                \ob_start();
            }
            self::lostResponse();

            return;
        }

        if ($body !== '') {
            self::defaultContentType();
        }
        echo $body;
    }

    private static function topBuffer(): ?string
    {
        $name = \ob_get_status()['name'] ?? null;

        return \is_string($name) ? $name : null;
    }

    private static function server(string $name, string $default): string
    {
        $value = $_SERVER[$name] ?? null;

        return \is_string($value) && $value !== '' ? $value : $default;
    }

    private static function lostResponse(): void
    {
        $request = \sprintf('%s %s', self::server('REQUEST_METHOD', 'GET'), self::server('REQUEST_URI', '/'));
        \error_log('pam-leaf: the response of '.$request
            .' was written past PAM\'s output buffers and is lost; it was answered with 500. '
            .'Before PAM 2.2.43, routes cannot wait on PAM async APIs (Pam\\Async, Pam\\Http\\Client): upgrade PAM, or see "Known limitations" in the pam-leaf README.');

        if (\headers_sent()) {
            return;
        }

        // Leaf sets the status with a raw "HTTP/1.1 200 OK" header, which
        // http_response_code() cannot override
        \header_remove();
        \header('Content-Type: text/plain; charset=UTF-8', true, 500);
        echo "500 Internal Server Error: the response was lost (see the worker's log).\n";
    }

    /**
     * PHP's SAPIs label a body sent without a Content-Type with
     * `default_mimetype` and `default_charset` (text/html; charset=UTF-8),
     * and Leaf's pages (404, maintenance, crash) rely on it. PAM would label
     * it text/plain.
     */
    private static function defaultContentType(): void
    {
        foreach (\headers_list() as $header) {
            if (\stripos($header, 'content-type:') === 0) {
                return;
            }
        }

        $type = (string) \ini_get('default_mimetype');
        if ($type === '') {
            return;
        }

        $charset = (string) \ini_get('default_charset');
        \header('Content-Type: '.$type.($charset !== '' && \stripos($type, 'text/') === 0 ? '; charset='.$charset : ''));
    }
}
