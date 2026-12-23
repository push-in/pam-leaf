<?php

// The Leaf application benchmarks/run.sh serves with every runtime it compares.
// The same file runs under PHP-FPM, FrankenPHP's worker mode and pam-leaf.

require __DIR__.'/vendor/autoload.php';

app()->config('debug', false);

// plain JSON, the floor of what a Leaf route costs
app()->get('/', function () {
    response()->json(['hello' => 'world']);
});

// a route parameter, a query parameter and a header
app()->get('/users/{id}', function ($id) {
    response()->json([
        'id' => (int) $id,
        'fields' => request()->get('fields'),
        'agent' => request()->headers('User-Agent'),
    ]);
});

// a page of 50 records built and encoded per request, like an API listing
app()->get('/posts', function () {
    $page = max(1, (int) request()->get('page', 1));
    $posts = [];
    for ($i = 1; $i <= 50; $i++) {
        $id = ($page - 1) * 50 + $i;
        $posts[] = [
            'id' => $id,
            'title' => 'Post number '.$id,
            'slug' => 'post-number-'.$id,
            'tags' => ['leaf', 'php', 'benchmark'],
            'score' => round(sin($id) * 100, 2),
        ];
    }
    response()->json(['page' => $page, 'data' => $posts]);
});

app()->run();
