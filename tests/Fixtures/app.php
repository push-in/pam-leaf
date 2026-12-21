<?php

declare(strict_types=1);

// A Leaf application with what pam-leaf has to keep apart between requests.

use Pam\Leaf\Tests\Fixtures\Visitor;

Visitor::$boots++;
echo 'boot output does not belong to a response';

if (LEAF_WORKER) {
    // what modules such as leafs/auth do for the signed-in user
    app()->onWorkerRequest(static function (): void {
        Visitor::$name = null;
    });
}

app()->get('/', static function (): void {
    response()->json(['boots' => Visitor::$boots, 'query' => request()->get('q')]);
});

app()->get('/login/{name}', static function (string $name): void {
    Visitor::$name = $name;
    response()->json(['me' => Visitor::$name]);
});

app()->get('/me', static function (): void {
    response()->json(['me' => Visitor::$name]);
});

app()->get('/exit', static function (): void {
    response()->exit('stopped here', 409);
    echo 'never written';
});

app()->get('/redirect', static function (): void {
    response()->redirect('/elsewhere');
});

app()->get('/boom', static function (): void {
    throw new RuntimeException('boom');
});

app()->get('/echo', static function (): void {
    echo '<p>echoed</p>';
});

app()->get('/echo-xml', static function (): void {
    // until the worker ends: test it alone
    ini_set('default_mimetype', 'application/xml');
    echo '<p/>';
});

app()->get('/session', static function (): void {
    session()->set('seen', true);
    response()->json(['secure' => app()->config('session.cookie')['secure'] ?? null]);
});

app()->get('/suspend', static function (): void {
    // what PAM does to the buffers above its own while a request waits on a
    // PAM async API (a known PAM limitation, see the README): pam-leaf's buffer is gone
    echo (string) ob_get_clean();
    response()->json(['waited' => true]);
});

app()->get('/defer', static function (): void {
    app()->defer(static function (): void {
        Visitor::$deferred[] = (string) request()->getPath();
    });
    response()->plain('deferred');
});

app()->run();
