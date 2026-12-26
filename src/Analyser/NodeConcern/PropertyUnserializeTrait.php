<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\NodeConcern;

use function array_is_list;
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
 * unserialize() also allocates every empty array, and builds every list as a
 * hash table about twice the size of a packed list: an empty array is swapped
 * for the shared one, and a list is repacked. Strings are kept once each while
 * {@see SharedStrings} is on.
 */
trait PropertyUnserializeTrait
{
    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        // By reference: a static property is looked up again on every access.
        $strings = &SharedStrings::$strings;

        foreach ($data as $property => $value) {
            if ($value === []) {
                $value = [];
            } elseif (is_array($value) && array_is_list($value)) {
                if ($strings !== null && is_string($value[0])) {
                    $sharedStrings = [];

                    /** @var string $string a list holds either strings or nodes, never both */
                    foreach ($value as $string) {
                        $sharedStrings[] = $strings[$string] ??= $string;
                    }

                    $value = $sharedStrings;
                } else {
                    $value = [...$value];
                }
            } elseif ($strings !== null && is_string($value)) {
                $value = $strings[$value] ??= $value;
            }

            $this->{$property} = $value;
        }
    }
}
