<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\NodeConcern;

use function array_is_list;
use function is_array;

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
 * for the shared one, and a list is repacked.
 */
trait PropertyUnserializeTrait
{
    /** @param array<string, mixed> $data */
    public function __unserialize(array $data): void
    {
        foreach ($data as $property => $value) {
            if ($value === []) {
                $value = [];
            } elseif (is_array($value) && array_is_list($value)) {
                $value = [...$value];
            }

            $this->{$property} = $value;
        }
    }
}
