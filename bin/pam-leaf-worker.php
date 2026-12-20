<?php

declare(strict_types=1);

/*
 * The worker script `pam leaf:start` runs in every PAM worker: it boots the
 * Leaf application once and hands it each request PAM receives.
 */

if (!class_exists(\Pam\Http\Server::class)) {
    fwrite(STDERR, "pam-leaf: run this script with PAM (pam leaf:start).\n");

    exit(64);
}

$environment = static function (string $name): ?string {
    $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

    return is_string($value) && $value !== '' ? $value : null;
};

$entry = $environment('PAM_LEAF_ENTRY') ?? getcwd().'/index.php';
if (!is_file($entry)) {
    fwrite(STDERR, "pam-leaf: cannot find the Leaf entry script {$entry}.\n");

    exit(66);
}
$entry = (string) realpath($entry);

// PAM loads the project's Composer autoloader before this script. It is
// loaded here too for projects whose vendor/ PAM did not find.
if (!class_exists(\Pam\Leaf\Worker::class)) {
    $autoload = $environment('PAM_LEAF_AUTOLOAD') ?? dirname($entry).'/vendor/autoload.php';
    if (!is_file($autoload)) {
        fwrite(STDERR, "pam-leaf: Composer's autoloader was not found at {$autoload}. Did you run composer install?\n");

        exit(66);
    }

    require_once $autoload;
}

$reason = \Pam\Leaf\Worker::unsupportedReason();
if ($reason !== null) {
    fwrite(STDERR, "pam-leaf: {$reason}\n");

    exit(78);
}

\Pam\Leaf\Worker::boot($entry);

\Pam\Http\Server::createNative(static function (\Pam\Http\Response $response): \Pam\Http\Response {
    \Pam\Leaf\Worker::handle();

    return $response;
})->listen(
    (int) ($environment('PAM_LEAF_PORT') ?? '8000'),
    $environment('PAM_LEAF_HOST') ?? '127.0.0.1',
    // Leaf keeps the current request in static state: one request at a time per worker.
    ['maxConcurrentRequests' => 1],
);
