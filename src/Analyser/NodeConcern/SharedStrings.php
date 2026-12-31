<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\NodeConcern;

/**
 * Share strings and lists of strings across worker results.
 *
 * unserialize() allocates every string it reads, so the path of a file and the
 * name of a dependency exist once per node that holds them. While sharing is
 * on, {@see PropertyUnserializeTrait} and the member node classes keep one copy
 * of each string, and of each list {@see self::list()} has seen before.
 *
 * @internal
 */
final class SharedStrings
{
    /** @var array<string, string>|null String => itself; null while sharing is off */
    public static ?array $strings = null;

    /** @var array<string, array{string}> String => the list of it alone */
    public static array $singleLists = [];

    /** @var array<string, array<string, array{string, string}>> First string => second string => the list of both */
    public static array $pairLists = [];

    /** @var list<string> The last list of three strings or more */
    public static array $longList = [];

    public static function start(): void
    {
        self::$strings     = [];
        self::$singleLists = [];
        self::$pairLists   = [];
        self::$longList    = [];
    }

    /** Releases the lookup tables; the nodes keep the strings and lists they share. */
    public static function stop(): void
    {
        self::$strings     = null;
        self::$singleLists = [];
        self::$pairLists   = [];
        self::$longList    = [];
    }

    /**
     * The packed list of the shared strings, to call while sharing is on.
     *
     * A list of one or two strings is the same array for every node that holds
     * it. A longer one rarely comes back in another node, yet a node often
     * holds it twice in a row (e.g. dependencies and classDependencies), so
     * only the last one is remembered.
     *
     * @param non-empty-list<string> $list
     * @return non-empty-list<string>
     */
    public static function list(array $list): array
    {
        $first = $list[0];

        if (! isset($list[1])) {
            return self::$singleLists[$first] ??= [self::$strings[$first] ??= $first];
        }

        if (! isset($list[2])) {
            $second = $list[1];

            return self::$pairLists[$first][$second] ??= [
                self::$strings[$first]  ??= $first,
                self::$strings[$second] ??= $second,
            ];
        }

        if ($list !== self::$longList) {
            self::$longList = [];

            foreach ($list as $string) {
                self::$longList[] = self::$strings[$string] ??= $string;
            }
        }

        return self::$longList;
    }
}
