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
app()->get('/echo-html', function () {
    echo '<p>echoed</p>';
});

app()->run();
