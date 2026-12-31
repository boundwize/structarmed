<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\NodeConcern;

/**
 * Share strings and short lists of strings across worker results.
 *
 * unserialize() allocates every string it reads, so the path of a file and the
 * name of a dependency exist once per node that holds them. While sharing is
 * on, {@see PropertyUnserializeTrait} and the member node classes keep one copy
 * of each string and each 1- or 2-string list across nodes.
 *
 * @internal
 */
final class SharedStrings
{
    /** @var array<string, string>|null String => itself; null while sharing is off */
    public static ?array $strings = null;

    /** @var array<string, array{string}> String => the shared 1-string list */
    public static array $singleLists = [];

    /** @var array<string, array{string, string}> Pair key => the shared 2-string list */
    public static array $pairLists = [];

    public static function start(): void
    {
        self::$strings     = [];
        self::$singleLists = [];
        self::$pairLists   = [];
    }

    /** Releases the lookup tables; the nodes keep the strings and lists they share. */
    public static function stop(): void
    {
        self::$strings     = null;
        self::$singleLists = [];
        self::$pairLists   = [];
    }
}
