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

// not timed: the PHP settings this worker really runs with, which run.sh
// records for every runtime and requires to match before timing anything
app()->get('/settings', function () {
    $status = function_exists('opcache_get_status') ? opcache_get_status(false) : false;
    $flag = fn (string $name) => filter_var(ini_get($name), FILTER_VALIDATE_BOOLEAN);
    response()->json([
        'php' => PHP_VERSION,
        'sapi' => PHP_SAPI,
        'opcache' => $status['opcache_enabled'] ?? false,
        'jit' => ini_get('opcache.jit'),
        'jit_on' => $status['jit']['on'] ?? false,
        'jit_buffer_size' => $status['jit']['buffer_size'] ?? 0,
        'validate_timestamps' => $flag('opcache.validate_timestamps'),
        'memory_limit' => ini_get('memory_limit'),
        'realpath_cache_size' => ini_get('realpath_cache_size'),
        'extensions' => count(get_loaded_extensions()),
    ]);
});

app()->run();
