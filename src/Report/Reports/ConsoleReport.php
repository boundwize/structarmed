<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Report\Reports;

use Boundwize\StructArmed\Cli\ColorSupport;
use Boundwize\StructArmed\Report\ReportInterface;
use Boundwize\StructArmed\Report\SummaryTable;
use Boundwize\StructArmed\Rule\RuleViolationCollection;
use Boundwize\StructArmed\Util\Path;
use Boundwize\StructArmed\Version;

use function implode;
use function sprintf;
use function str_repeat;
use function strlen;

use const PHP_EOL;

final readonly class ConsoleReport implements ReportInterface
{
    public function __construct(
        private bool $withSummary = false,
        private ?string $configFile = null,
        private ?bool $useColor = null
    ) {
    }

    public function render(RuleViolationCollection $ruleViolationCollection, float $elapsedSeconds): string
    {
        $lines     = [];
        $heading   = sprintf('StructArmed %s — Architecture Enforcement', Version::current());
        $lineWidth = strlen($heading);

        $lines[] = '';
        $lines[] = $heading;
        $lines[] = str_repeat('=', $lineWidth);

        if ($this->configFile !== null) {
            // A relative config path is printed as the absolute path in effect.
            $lines[] = 'Configuration: ' . Path::normalise($this->configFile, canonicalise: true);
        }

        if ($ruleViolationCollection->isEmpty()) {
            $lines[] = '';

            if ($this->withSummary) {
                $lines = [...$lines, ...SummaryTable::lines($ruleViolationCollection), ''];
            }

            $lines[] = sprintf('✅  No violations found. (%.2fs)', $elapsedSeconds);
            $lines[] = '';

            return implode(PHP_EOL, $lines);
        }

        $useColor       = $this->useColor ?? ColorSupport::detect();
        $violationCount = $ruleViolationCollection->count();
        $pluralSuffix   = $violationCount === 1 ? '' : 's';

        $lines[] = '';
        $lines[] = sprintf('Found %d violation%s:', $violationCount, $pluralSuffix);
        $lines[] = str_repeat('─', $lineWidth);

        foreach ($ruleViolationCollection as $violation) {
            $lines[] = '';
            $lines[] = sprintf('%s  [%s]', ColorSupport::wrap('✗', '91', $useColor), $violation->ruleKey);
            $lines[] = sprintf('   %s', $violation->message);
            $lines[] = sprintf('   → %s:%d', $violation->file, $violation->line);

            if ($violation->layer !== null) {
                $lines[] = sprintf('   Layer: %s', $violation->layer);
            }

            if ($violation->fixable) {
                $lines[] = '   💡 Hint: run again with --fix to automatically fix this violation.';
            }
        }

        $lines[] = '';
        $lines[] = str_repeat('─', $lineWidth);

        if ($this->withSummary) {
            $lines[] = '';
            $lines   = [...$lines, ...SummaryTable::lines($ruleViolationCollection)];
        }

        $lines[] = sprintf(
            '%d violation%s found  •  %.2fs',
            $violationCount,
            $pluralSuffix,
            $elapsedSeconds
        );
        $lines[] = '';

        return implode(PHP_EOL, $lines);
    }
}
