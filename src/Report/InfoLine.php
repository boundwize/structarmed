<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Report;

use Boundwize\StructArmed\Cli\ColorSupport;

use function sprintf;

/**
 * An informational line printed next to a report, its label cyan when colors are supported,
 * or as the caller decides with $useColor.
 */
final class InfoLine
{
    public static function render(string $message, ?bool $useColor = null): string
    {
        return sprintf(
            '%s %s',
            ColorSupport::wrap('Info:', '36', $useColor ?? ColorSupport::detect()),
            $message
        );
    }
}
