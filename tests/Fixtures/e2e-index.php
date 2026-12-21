<?php

// The Leaf application tests/tools/e2e.sh serves with pam-leaf.

require __DIR__.'/vendor/autoload.php';

final class Visitor
{
    public static ?string $name = null;

    public static int $boots = 0;
}

Visitor::$boots++;
echo "boot output\n";
session_save_path(__DIR__.'/sessions');

if (LEAF_WORKER) {
    // what leafs/auth does for the signed-in user
    app()->onWorkerRequest(function () {
        Visitor::$name = null;
    });
}

app()->get('/', function () {
    response()->json(['boots' => Visitor::$boots, 'q' => request()->get('q')]);
});
app()->post('/echo', function () {
    response()->json(['body' => request()->body(), 'header' => request()->headers('X-Test')]);
});
app()->get('/login/{name}', function ($name) {
    Visitor::$name = $name;
    response()->json(['me' => Visitor::$name]);
});
app()->get('/me', function () {
    response()->json(['me' => Visitor::$name]);
});
app()->get('/redirect', function () {
    response()->redirect('/?q=moved');
});
app()->get('/exit', function () {
    response()->exit('stopped here', 409);
});
app()->get('/boom', function () {
    throw new RuntimeException('boom');
});
app()->get('/visitor', function () {
    $own = [request()->get('u'), request()->headers('X-User'), $_COOKIE['u'] ?? null];
    if (request()->get('wait') === 'async') {
        // suspends the request: PAM may start another one in this worker meanwhile
        \Pam\Async\delay(0.2);
    } else {
        usleep(200000);
    }
    response()->json(['own' => $own, 'now' => [request()->get('u'), request()->headers('X-User'), $_COOKIE['u'] ?? null]]);
});
app()->get('/session/login/{name}', function ($name) {
    session()->set('user', $name);
    response()->json(['user' => session()->get('user')]);
});
app()->get('/session/close', function () {
    $user = session()->get('user');
    \Leaf\Http\Session::close();
    response()->json(['user' => $user, 'closed' => \Leaf\Http\Session::isClosed()]);
});
app()->get('/session/me', function () {
    response()->json(['user' => session()->get('user')]);
});
app()->get('/wait', function () {
    // suspends the request: PAM takes pam-leaf's buffer away meanwhile (a known PAM limitation, see the README)
    \Pam\Async\delay(0.05);
    response()->json(['waited' => true]);
});
app()->get('/drain', function () {
    // what a download does before streaming a file: drop every buffer, PAM's included
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    echo 'drained-body';
});
app()->get('/echo-html', function () {
    echo '<p>echoed</p>';
});

app()->run();
