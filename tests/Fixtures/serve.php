<?php

declare(strict_types=1);

/*
 * Boots tests/Fixtures/app.php with Pam\Leaf\Worker and serves the requests
 * given as JSON in argv[1] the way a PAM worker does, one after the other in
 * this process. Prints what each request produced as JSON, on the last line:
 * what comes before it reached the worker's stdout.
 */

use Pam\Leaf\Tests\Fixtures\Visitor;
use Pam\Leaf\Worker;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';

/** @var list<string> $argv */
/** @var list<array{0: string, 1: string, 2?: array<string, string>}> $requests */
$requests = json_decode($argv[1] ?? '[]', true, 512, JSON_THROW_ON_ERROR);
$entry = $argv[2] ?? __DIR__.'/app.php';

$report = ['reason' => Worker::unsupportedReason(), 'sapi' => PHP_SAPI];
if ($report['reason'] !== null) {
    echo "\n".json_encode($report, JSON_THROW_ON_ERROR);

    exit(0);
}

// the buffer PAM keeps around a request
ob_start();

try {
    Worker::boot($entry);
} catch (LogicException $exception) {
    $report['bootError'] = $exception->getMessage();
}
$report['bootLeftover'] = ob_get_contents();

$responses = [];
// what PAM's worker has: somewhere writable for sessions
ini_set('session.save_path', sys_get_temp_dir());

foreach ($requests as $request) {
    [$method, $uri] = $request;
    unset($_SERVER['HTTPS']);
    $_SERVER = array_merge($_SERVER, $request[2] ?? []);
    $_SERVER['REQUEST_METHOD'] = $method;
    $_SERVER['REQUEST_URI'] = $uri;
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    $_GET = [];
    parse_str((string) parse_url($uri, PHP_URL_QUERY), $_GET);
    $_REQUEST = $_GET;

    // PAM starts each request with no headers; the status line cannot be reset
    // in-process, so tests order their requests to never depend on it
    header_remove();
    ob_clean();
    $level = ob_get_level();

    try {
        Worker::handle();
        $error = null;
    } catch (Throwable $throwable) {
        $error = $throwable::class.': '.$throwable->getMessage();
    }

    $responses[] = [
        'status' => http_response_code(),
        'headers' => headers_list(),
        'body' => ob_get_contents(),
        'levelKept' => ob_get_level() === $level,
        'error' => $error,
    ];
}

ob_end_clean();

$report['responses'] = $responses;
$report['deferred'] = Visitor::$deferred;
$report['boots'] = Visitor::$boots;

echo "\n".json_encode($report, JSON_THROW_ON_ERROR);
