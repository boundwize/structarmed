<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\NodeConcern;

use function count;
use function is_string;

/**
 * Share strings and single-string lists across worker results.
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

    /** @var array<string, array{string}> String => the list of only that string */
    public static array $singleStringLists = [];

    /**
     * A list contains either nodes or strings. Single-string lists repeat
     * often enough to share the array as well as the string.
     *
     * @param non-empty-list<mixed> $values
     * @return non-empty-list<mixed>
     */
    public static function repackList(array $values): array
    {
        $strings = &self::$strings;
        if ($strings === null || ! is_string($values[0])) {
            return [...$values];
        }

        if (count($values) === 1) {
            $string = $values[0];
            if (! isset(self::$singleStringLists[$string])) {
                $sharedString                     = $strings[$string] ??= $string;
                self::$singleStringLists[$string] = [$sharedString];
            }

            return self::$singleStringLists[$string];
        }

        $shared = [];

        /** @var string $string */
        foreach ($values as $string) {
            $shared[] = $strings[$string] ??= $string;
        }

        return $shared;
    }

    public static function start(): void
    {
        self::$strings           = [];
        self::$singleStringLists = [];
    }

    /** Releases the lookup tables; the nodes keep the strings and lists they share. */
    public static function stop(): void
    {
        self::$strings           = null;
        self::$singleStringLists = [];
    }
}
