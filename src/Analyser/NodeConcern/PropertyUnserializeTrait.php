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
 * Replace empty arrays with the shared empty array and repack lists, which
 * unserialize() builds as larger hash tables. While sharing is enabled, keep
 * one copy of each string and each single-string list across nodes.
 */
trait PropertyUnserializeTrait
{
    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        // By reference: a static property is looked up again on every access.
        $strings = &SharedStrings::$strings;

        foreach ($data as $property => $value) {
            if (is_array($value)) {
                if ($value === []) {
                    $value = [];
                } elseif (array_is_list($value)) {
                    $value = SharedStrings::repackList($value);
                }
            } elseif (is_string($value) && $strings !== null) {
                $value = $strings[$value] ??= $value;
            }

            $this->{$property} = $value;
        }
    }
}
