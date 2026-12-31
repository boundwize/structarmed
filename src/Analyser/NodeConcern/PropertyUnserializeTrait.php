<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\NodeConcern;

use function array_is_list;
use function count;
use function is_array;
use function is_string;

/**
 * @internal
 *
 * Without __unserialize(), unserialize() builds a property hash table on every
 * object and keeps it, which roughly doubles what a node graph costs. Worker
 * results reach the coordinator through serialize(), so on a large project
 * this halves what the coordinator holds.
 *
 * Replace empty arrays with the shared empty array and repack lists, which
 * unserialize() builds as larger hash tables. While sharing is enabled, keep
 * one copy of each string, each 1- or 2-string list across nodes (exact match
 * so embedded null bytes cannot collide), and reuse identical longer string
 * lists within the same node (e.g. dependencies, functionCalls, and
 * nonClassDependencies).
 */
trait PropertyUnserializeTrait
{
    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        // By reference: a static property is looked up again on every access.
        $strings = &SharedStrings::$strings;
        $singles = &SharedStrings::$singleLists;
        $pairs   = &SharedStrings::$pairLists;
        $prev1   = null;
        $prev2   = null;

        foreach ($data as $property => $value) {
            if (is_string($value)) {
                if ($strings !== null) {
                    $value = $strings[$value] ??= $value;
                }
            } elseif (is_array($value)) {
                if ($value === []) {
                    $value = [];
                } elseif (array_is_list($value)) {
                    $first = $value[0];

                    if ($strings !== null && is_string($first)) {
                        $count = count($value);

                        if ($count === 1) {
                            $value = $singles[$first] ??= [$strings[$first] ??= $first];
                        } elseif ($count === 2) {
                            /** @var string $second a list holds either strings or nodes, never both */
                            $second = $value[1];
                            $key    = $first . "\0" . $second;
                            $shared = $pairs[$key] ?? null;

                            if ($shared === $value) {
                                $value = $shared;
                            } else {
                                $value = $pairs[$key] = [
                                    $strings[$first]  ??= $first,
                                    $strings[$second] ??= $second,
                                ];
                            }
                        } elseif ($prev1 === $value) {
                            $value = $prev1;
                        } elseif ($prev2 === $value) {
                            $value = $prev2;
                        } else {
                            $shared = [];

                            /** @var string $string a list holds either strings or nodes, never both */
                            foreach ($value as $string) {
                                $shared[] = $strings[$string] ??= $string;
                            }

                            $prev2 = $prev1;
                            $prev1 = $shared;
                            $value = $shared;
                        }
                    } else {
                        $value = [...$value];
                    }
                }
            }

            $this->{$property} = $value;
        }
    }
}
