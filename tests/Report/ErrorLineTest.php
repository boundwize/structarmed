<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Report;

use Boundwize\StructArmed\Cli\Usage;
use Boundwize\StructArmed\Report\ErrorLine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function getenv;
use function putenv;

use const PHP_EOL;

#[CoversClass(ErrorLine::class)]
final class ErrorLineTest extends TestCase
{
    public function testRenderColorsOnlyTheLabelWhenColorsAreSupported(): void
    {
        $previousNoColor    = getenv('NO_COLOR');
        $previousForceColor = getenv('FORCE_COLOR');

        try {
            putenv('NO_COLOR');
            putenv('FORCE_COLOR=1');
            $colored = ErrorLine::render('Something went wrong.');

            putenv('NO_COLOR=1');
            $plain = ErrorLine::render('Something went wrong.');
        } finally {
            putenv($previousNoColor === false ? 'NO_COLOR' : 'NO_COLOR=' . $previousNoColor);
            putenv($previousForceColor === false ? 'FORCE_COLOR' : 'FORCE_COLOR=' . $previousForceColor);
        }

        // the reset comes right after the label, so the red background never reaches the message
        $this->assertSame("\033[41mError:\033[0m Something went wrong." . PHP_EOL, $colored);
        $this->assertSame('Error: Something went wrong.' . PHP_EOL, $plain);
    }

    public function testRenderFollowsGivenColorChoiceOverDetection(): void
    {
        $previousNoColor    = getenv('NO_COLOR');
        $previousForceColor = getenv('FORCE_COLOR');

        try {
            putenv('NO_COLOR=1');
            $colored = ErrorLine::render('Something went wrong.', true);

            putenv('NO_COLOR');
            putenv('FORCE_COLOR=1');
            $plain = ErrorLine::render('Something went wrong.', false);
        } finally {
            putenv($previousNoColor === false ? 'NO_COLOR' : 'NO_COLOR=' . $previousNoColor);
            putenv($previousForceColor === false ? 'FORCE_COLOR' : 'FORCE_COLOR=' . $previousForceColor);
        }

        $this->assertSame("\033[41mError:\033[0m Something went wrong." . PHP_EOL, $colored);
        $this->assertSame('Error: Something went wrong.' . PHP_EOL, $plain);
    }

    public function testRenderEndsWithOneLineEndingWithoutHelp(): void
    {
        $this->assertSame(
            'Error: Something went wrong.' . PHP_EOL,
            ErrorLine::render('Something went wrong.', false, printHelp: false)
        );
    }

    public function testRenderAppendsUsageAfterBlankLineWithHelp(): void
    {
        $this->assertSame(
            'Error: Something went wrong.' . PHP_EOL . PHP_EOL . Usage::render(),
            ErrorLine::render('Something went wrong.', false, printHelp: true)
        );
        $this->assertSame(
            "\033[41mError:\033[0m Something went wrong." . PHP_EOL . PHP_EOL . Usage::render(),
            ErrorLine::render('Something went wrong.', true, printHelp: true)
        );
    }
}
