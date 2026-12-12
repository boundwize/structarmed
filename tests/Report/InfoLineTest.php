<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Report;

use Boundwize\StructArmed\Report\InfoLine;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function getenv;
use function putenv;

#[CoversClass(InfoLine::class)]
final class InfoLineTest extends TestCase
{
    public function testRenderColorsOnlyTheLabelWhenColorsAreSupported(): void
    {
        $previousNoColor    = getenv('NO_COLOR');
        $previousForceColor = getenv('FORCE_COLOR');

        try {
            putenv('NO_COLOR');
            putenv('FORCE_COLOR=1');
            $colored = InfoLine::render('Something worth knowing.');

            putenv('NO_COLOR=1');
            $plain = InfoLine::render('Something worth knowing.');
        } finally {
            putenv($previousNoColor === false ? 'NO_COLOR' : 'NO_COLOR=' . $previousNoColor);
            putenv($previousForceColor === false ? 'FORCE_COLOR' : 'FORCE_COLOR=' . $previousForceColor);
        }

        $this->assertSame("\033[36mInfo:\033[0m Something worth knowing.", $colored);
        $this->assertSame('Info: Something worth knowing.', $plain);
    }

    public function testRenderFollowsGivenColorChoiceOverDetection(): void
    {
        $previousNoColor    = getenv('NO_COLOR');
        $previousForceColor = getenv('FORCE_COLOR');

        try {
            putenv('NO_COLOR=1');
            $colored = InfoLine::render('Something worth knowing.', true);

            putenv('NO_COLOR');
            putenv('FORCE_COLOR=1');
            $plain = InfoLine::render('Something worth knowing.', false);
        } finally {
            putenv($previousNoColor === false ? 'NO_COLOR' : 'NO_COLOR=' . $previousNoColor);
            putenv($previousForceColor === false ? 'FORCE_COLOR' : 'FORCE_COLOR=' . $previousForceColor);
        }

        $this->assertSame("\033[36mInfo:\033[0m Something worth knowing.", $colored);
        $this->assertSame('Info: Something worth knowing.', $plain);
    }
}
