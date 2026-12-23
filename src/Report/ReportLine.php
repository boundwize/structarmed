<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Report;

use function str_repeat;

use const PHP_EOL;

final class ReportLine
{
    public static function newLine(int $count = 1): string
    {
        return str_repeat(PHP_EOL, $count);
    }
}
