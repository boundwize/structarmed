<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Util;

use function preg_match;
use function str_starts_with;

final class Utf8Encoding
{
    public const BOM = "\xEF\xBB\xBF";

    public static function hasBom(string $contents): bool
    {
        return str_starts_with($contents, self::BOM);
    }

    public static function isValid(string $contents): bool
    {
        return preg_match('//u', $contents) === 1;
    }
}
