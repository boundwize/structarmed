<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\NodeConcern;

use function array_key_last;
use function is_string;

/**
 * Share strings and lists of strings across worker results.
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

    /** @var array<string, non-empty-list<string>> Last string of a list => the latest list ending with it */
    public static array $stringLists = [];

    /**
     * A list contains either nodes or strings. Lists of strings repeat often
     * enough, e.g. the layers of a class, to share the array as well as its
     * strings: a list is reused when the latest one ending with the same
     * string holds the same strings.
     *
     * @param non-empty-list<mixed> $values
     * @return non-empty-list<mixed>
     */
    public static function repackList(array $values): array
    {
        $strings = &self::$strings;
        $last    = $values[array_key_last($values)];

        if ($strings === null || ! is_string($last)) {
            return [...$values];
        }

        $shared = self::$stringLists[$last] ?? null;

        if ($shared === $values) {
            return $shared;
        }

        $shared = [];

        /** @var string $string */
        foreach ($values as $string) {
            $shared[] = $strings[$string] ??= $string;
        }

        return self::$stringLists[$last] = $shared;
    }

    public static function start(): void
    {
        self::$strings     = [];
        self::$stringLists = [];
    }

    /** Releases the lookup tables; the nodes keep the strings and lists they share. */
    public static function stop(): void
    {
        self::$strings     = null;
        self::$stringLists = [];
    }
}
