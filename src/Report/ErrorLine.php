<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Report;

use Boundwize\StructArmed\Cli\ColorSupport;
use Boundwize\StructArmed\Cli\Usage;

use function sprintf;

use const PHP_EOL;

/**
 * An error line printed next to a report, its background label red when colors are supported,
 * or as the caller decides with $useColor.
 *
 * @link https://gist.github.com/fnky/458719343aabd01cfb17a3a4f7296797  ANSI Escape Codes
 */
final class ErrorLine
{
    public static function render(
        string $message,
        ?bool $useColor = null,
        bool $printHelp = false,
    ): string {
        $rendered = sprintf(
            '%s %s',
            ColorSupport::wrap('Error:', '41', $useColor ?? ColorSupport::detect()),
            $message,
        ) . PHP_EOL;

        if ($printHelp) {
            $rendered .= PHP_EOL . Usage::render();
        }

        return $rendered;
    }
}
