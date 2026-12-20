<?php

declare(strict_types=1);

// An entry script that registers routes and never calls app()->run().
app()->get('/', static function (): void {
    response()->plain('unreachable');
});
