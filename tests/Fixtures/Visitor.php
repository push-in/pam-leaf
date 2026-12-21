<?php

declare(strict_types=1);

namespace Pam\Leaf\Tests\Fixtures;

/**
 * Per-visitor state kept in static properties, the way Leaf modules keep it.
 */
final class Visitor
{
    public static ?string $name = null;

    public static int $boots = 0;

    /** @var list<string> */
    public static array $deferred = [];
}
