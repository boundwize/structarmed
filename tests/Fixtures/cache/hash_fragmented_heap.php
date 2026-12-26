<?php

declare(strict_types=1);

use Boundwize\StructArmed\Cache\FileHashProvider;

if (! isset($argv[1], $argv[2])) {
    exit(2);
}

require $argv[1];

// Keep small allocations alive between free blocks, leaving plenty of total
// free heap but insufficient contiguous space for a multi-megabyte read.
$blocks = [];
while (memory_get_usage(true) < 126 * 1024 * 1024) {
    $blocks[] = str_repeat('x', 8192);
}

foreach ($blocks as $index => $block) {
    if ($index % 2 === 0) {
        unset($blocks[$index]);
    }
}
unset($block);

echo (new FileHashProvider())->hash($argv[2]);
