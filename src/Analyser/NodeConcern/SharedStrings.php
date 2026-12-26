<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\NodeConcern;

/**
 * The strings of the nodes being unserialized, each kept once.
 *
 * unserialize() allocates every string it reads, so the path of a file and the
 * name of a dependency exist once per node that holds them. While sharing is
 * on, {@see PropertyUnserializeTrait} swaps each for the first one of its value.
 *
 * @internal
 */
final class SharedStrings
{
    /** @var array<string, string>|null String => itself; null while sharing is off */
    public static ?array $strings = null;

    public static function start(): void
    {
        self::$strings = [];
    }

    /** Releases the lookup table; the nodes keep the strings they share. */
    public static function stop(): void
    {
        self::$strings = null;
    }
}
