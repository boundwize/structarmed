<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Report;

use Boundwize\StructArmed\Report\Reports\ConsoleReport;
use Boundwize\StructArmed\Report\Reports\GithubReport;
use Boundwize\StructArmed\Report\Reports\JsonReport;
use Boundwize\StructArmed\Report\Reports\SummaryReport;
use Boundwize\StructArmed\Report\SummaryTable;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Rule\RuleViolationCollection;
use Boundwize\StructArmed\Version;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function getenv;
use function implode;
use function json_decode;
use function putenv;
use function str_repeat;
use function strlen;

use const PHP_EOL;
use const PHP_FLOAT_EPSILON;

#[CoversClass(ConsoleReport::class)]
#[CoversClass(GithubReport::class)]
#[CoversClass(JsonReport::class)]
#[CoversClass(SummaryReport::class)]
#[CoversClass(SummaryTable::class)]
#[CoversClass(Version::class)]
final class ReportTest extends TestCase
{
    public function testConsoleReportRendersPassingResult(): void
    {
        $report = (new ConsoleReport())->render(new RuleViolationCollection(), 0.12);

        $this->assertStringContainsString('StructArmed ' . Version::current(), $report);
        $this->assertStringContainsString('No violations found', $report);
    }

    public function testConsoleReportRendersConfigurationFileBelowHeading(): void
    {
        $heading = 'StructArmed ' . Version::current() . ' — Architecture Enforcement';

        $this->assertSame(
            implode(PHP_EOL, [
                '',
                $heading,
                str_repeat('=', strlen($heading)),
                'Configuration: /project/structarmed.php',
                '',
                '✅  No violations found. (0.12s)',
                '',
            ]),
            (new ConsoleReport(configFile: '/project/structarmed.php'))->render(new RuleViolationCollection(), 0.12)
        );
        $this->assertStringNotContainsString(
            'Configuration:',
            (new ConsoleReport())->render(new RuleViolationCollection(), 0.12)
        );
    }

    public function testConsoleReportRendersConfigurationFileAboveViolations(): void
    {
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add($this->violation());

        $this->assertStringContainsString(
            implode(PHP_EOL, ['Configuration: /project/structarmed.php', '', 'Found 1 violation:']),
            (new ConsoleReport(configFile: '/project/structarmed.php'))->render($ruleViolationCollection, 0.34)
        );
    }

    public function testConsoleReportRendersViolationsWithLayer(): void
    {
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add($this->violation());

        $report = (new ConsoleReport())->render($ruleViolationCollection, 0.34);

        $this->assertStringContainsString('Found 1 violation:', $report);
        $this->assertStringContainsString('[rule.key]', $report);
        $this->assertStringContainsString('Layer: Domain', $report);
        $this->assertStringContainsString('1 violation found', $report);
    }

    public function testConsoleReportDoesNotRenderViolationCountPerRuleByDefault(): void
    {
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add($this->violation());

        $this->assertStringNotContainsString('Count', (new ConsoleReport())->render($ruleViolationCollection, 0.34));
    }

    public function testConsoleReportEndsWithViolationCountPerRuleWhenEnabled(): void
    {
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add($this->violation('psr4'));
        $ruleViolationCollection->add($this->violation('layer.may_not_depend_on'));
        $ruleViolationCollection->add($this->violation('layer.may_not_depend_on'));

        $report = (new ConsoleReport(withSummary: true))->render($ruleViolationCollection, 0.34);

        $this->assertStringContainsString('Found 3 violations:', $report);
        $this->assertStringEndsWith(
            implode(PHP_EOL, [
                '',
                'Rule                     Count',
                str_repeat('─', 30),
                'layer.may_not_depend_on      2',
                'psr4                         1',
                str_repeat('─', 30),
                '3 violations found  •  0.34s',
                '',
            ]),
            $report
        );
    }

    public function testConsoleReportRendersFixHintForFixableViolations(): void
    {
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add(new RuleViolation(
            message:   'Something failed',
            file:      '/src/Order.php',
            line:      10,
            className: 'App\\Domain\\Order',
            layer:     'Domain',
            ruleKey:   'rule.key',
            fixable:   true,
        ));

        $report = (new ConsoleReport())->render($ruleViolationCollection, 0.34);

        $this->assertStringContainsString('Hint: run again with --fix', $report);
    }

    public function testConsoleReportDoesNotRenderFixHintForNonFixableViolations(): void
    {
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add($this->violation());

        $report = (new ConsoleReport())->render($ruleViolationCollection, 0.34);

        $this->assertStringNotContainsString('Hint: run again with --fix', $report);
    }

    public function testConsoleReportFollowsGivenColorChoiceOverDetection(): void
    {
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add($this->violation());

        $previousNoColor    = getenv('NO_COLOR');
        $previousForceColor = getenv('FORCE_COLOR');

        try {
            putenv('NO_COLOR=1');
            $colored = (new ConsoleReport(useColor: true))->render($ruleViolationCollection, 0.34);

            putenv('NO_COLOR');
            putenv('FORCE_COLOR=1');
            $plain = (new ConsoleReport(useColor: false))->render($ruleViolationCollection, 0.34);
        } finally {
            putenv($previousNoColor === false ? 'NO_COLOR' : 'NO_COLOR=' . $previousNoColor);
            putenv($previousForceColor === false ? 'FORCE_COLOR' : 'FORCE_COLOR=' . $previousForceColor);
        }

        $this->assertStringContainsString("\033[91m✗\033[0m  [rule.key]", $colored);
        $this->assertStringContainsString('✗  [rule.key]', $plain);
    }

    public function testJsonReportEndsWithNewline(): void
    {
        $json = (new JsonReport())->render(new RuleViolationCollection(), 0.0);

        $this->assertStringEndsWith("\n", $json);
    }

    public function testJsonReportRendersPayload(): void
    {
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add($this->violation());

        $json = (new JsonReport())->render($ruleViolationCollection, 1.23);
        $data = json_decode($json, true);

        $this->assertIsArray($data);
        $this->assertIsArray($data['violations']);
        $this->assertIsArray($data['violations'][0]);
        $this->assertSame('rule.key', $data['violations'][0]['rule']);
        $this->assertArrayNotHasKey('fixable', $data['violations'][0]);
        $this->assertArrayNotHasKey('summary', $data);
        $this->assertSame(1, $data['total']);
        $this->assertFalse($data['passed']);
        $this->assertEqualsWithDelta(1.23, $data['elapsed'], PHP_FLOAT_EPSILON);
    }

    public function testJsonReportRendersInvalidUtf8Text(): void
    {
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add(new RuleViolation(
            message:   "Invalid byte \xB1",
            file:      '/src/Order.php',
            line:      10,
            className: 'App\\Domain\\Order',
            layer:     'Domain',
            ruleKey:   'rule.key',
        ));

        $data = json_decode((new JsonReport())->render($ruleViolationCollection, 1.23), true);

        $this->assertIsArray($data);
        $this->assertIsArray($data['violations']);
        $this->assertIsArray($data['violations'][0]);
        $this->assertIsString($data['violations'][0]['message']);
        $this->assertStringContainsString("\xEF\xBF\xBD", $data['violations'][0]['message']);
    }

    public function testJsonReportRendersSummaryWhenEnabled(): void
    {
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add($this->violation());

        $data = json_decode((new JsonReport(withSummary: true))->render($ruleViolationCollection, 1.23), true);

        $this->assertIsArray($data);
        $this->assertSame(['rule.key' => 1], $data['summary']);
    }

    public function testJsonReportRendersEmptySummaryAsObject(): void
    {
        $json = (new JsonReport(withSummary: true))->render(new RuleViolationCollection(), 0.0);

        $this->assertStringContainsString('"summary": {}', $json);
    }

    public function testJsonReportRendersBaselineInfoOnlyWhenGiven(): void
    {
        $baselineInfo = ['file' => 'structarmed-baseline.php', 'filtered_out' => 46, 'no_longer_found' => 2];

        $data              = json_decode(
            (new JsonReport(baselineInfo: $baselineInfo))->render(new RuleViolationCollection(), 0.0),
            true
        );
        $dataWithoutInfo   = json_decode((new JsonReport())->render(new RuleViolationCollection(), 0.0), true);
        $notConfiguredJson = (new JsonReport(
            baselineInfo: ['file' => null, 'filtered_out' => 0, 'no_longer_found' => null]
        ))->render(new RuleViolationCollection(), 0.0);

        $this->assertIsArray($data);
        $this->assertSame($baselineInfo, $data['baseline']);
        $this->assertSame(['violations', 'baseline', 'total', 'passed', 'elapsed'], array_keys($data));
        $this->assertIsArray($dataWithoutInfo);
        $this->assertArrayNotHasKey('baseline', $dataWithoutInfo);
        $this->assertStringContainsString('"file": null', $notConfiguredJson);
        $this->assertStringContainsString('"no_longer_found": null', $notConfiguredJson);
    }

    public function testSummaryReportRendersZeroRowTableForPassingResult(): void
    {
        $heading = 'StructArmed ' . Version::current() . ' — Architecture Enforcement';

        $this->assertSame(
            implode(PHP_EOL, [
                '',
                $heading,
                str_repeat('=', strlen($heading)),
                '',
                'Rule    Count',
                str_repeat('─', 13),
                '(none)      0',
                str_repeat('─', 13),
                '',
                '✅  No violations found. (0.12s)',
                '',
            ]),
            (new SummaryReport())->render(new RuleViolationCollection(), 0.12)
        );
    }

    public function testConsoleReportRendersZeroRowTableForPassingResultWhenSummaryEnabled(): void
    {
        $ruleViolationCollection = new RuleViolationCollection();

        $this->assertSame(
            (new SummaryReport())->render($ruleViolationCollection, 0.12),
            (new ConsoleReport(withSummary: true))->render($ruleViolationCollection, 0.12)
        );
        $this->assertStringNotContainsString(
            'Count',
            (new ConsoleReport())->render($ruleViolationCollection, 0.12)
        );
    }

    public function testSummaryReportRendersConfigurationFileBelowHeading(): void
    {
        $ruleViolationCollection = new RuleViolationCollection();

        $this->assertSame(
            (new ConsoleReport(withSummary: true, configFile: '/project/structarmed.php'))
                ->render($ruleViolationCollection, 0.12),
            (new SummaryReport('/project/structarmed.php'))->render($ruleViolationCollection, 0.12)
        );
        $this->assertStringContainsString(
            implode(PHP_EOL, ['Configuration: /project/structarmed.php', '', 'Rule    Count']),
            (new SummaryReport('/project/structarmed.php'))->render($ruleViolationCollection, 0.12)
        );
    }

    public function testSummaryReportRendersViolationCountPerRule(): void
    {
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add($this->violation('layer.may_not_depend_on'));
        $ruleViolationCollection->add($this->violation('psr4'));
        $ruleViolationCollection->add($this->violation('layer.may_not_depend_on'));

        $heading = 'StructArmed ' . Version::current() . ' — Architecture Enforcement';

        $this->assertSame(
            implode(PHP_EOL, [
                '',
                $heading,
                str_repeat('=', strlen($heading)),
                '',
                'Rule                     Count',
                str_repeat('─', 30),
                'layer.may_not_depend_on      2',
                'psr4                         1',
                str_repeat('─', 30),
                '3 violations found in 2 rules  •  0.34s',
                '',
            ]),
            (new SummaryReport())->render($ruleViolationCollection, 0.34)
        );

        $singleRuleViolationCollection = new RuleViolationCollection();
        $singleRuleViolationCollection->add($this->violation('psr4'));

        $this->assertStringEndsWith(
            '1 violation found in 1 rule  •  0.34s' . PHP_EOL,
            (new SummaryReport())->render($singleRuleViolationCollection, 0.34)
        );
    }

    public function testGithubReportRendersOnlyConsoleReportForPassingResult(): void
    {
        $ruleViolationCollection = new RuleViolationCollection();

        $this->assertSame(
            (new ConsoleReport())->render($ruleViolationCollection, 0.12),
            (new GithubReport('/project'))->render($ruleViolationCollection, 0.12)
        );
    }

    public function testGithubReportRendersConfigurationFileInConsoleReport(): void
    {
        $ruleViolationCollection = new RuleViolationCollection();

        $this->assertSame(
            (new ConsoleReport(configFile: '/project/structarmed.php'))->render($ruleViolationCollection, 0.12),
            (new GithubReport('/project', configFile: '/project/structarmed.php'))
                ->render($ruleViolationCollection, 0.12)
        );
    }

    public function testGithubReportRendersViolationCountPerRuleWhenEnabled(): void
    {
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add($this->violation());

        $this->assertDoesNotMatchRegularExpression(
            '/^rule\.key +1\R/m',
            (new GithubReport('/project'))->render($ruleViolationCollection, 0.34)
        );
        $this->assertMatchesRegularExpression(
            '/^rule\.key +1\R/m',
            (new GithubReport('/project', withSummary: true))->render($ruleViolationCollection, 0.34)
        );
    }

    public function testGithubReportRendersAnnotationsWithRelativePaths(): void
    {
        $ruleViolationCollection = new RuleViolationCollection();
        $ruleViolationCollection->add(new RuleViolation(
            message:   "Line one\nLine two: 100%",
            file:      '/project/src/Order.php',
            line:      10,
            className: 'App\\Domain\\Order',
            ruleKey:   'rule:key,with-separators',
        ));

        $report = (new GithubReport('/project'))->render($ruleViolationCollection, 0.34);

        $this->assertSame(
            '::error file=src/Order.php,line=10,title=rule%3Akey%2Cwith-separators::Line one%0ALine two: 100%25'
                . PHP_EOL
                . (new ConsoleReport())->render($ruleViolationCollection, 0.34),
            $report
        );
    }

    private function violation(string $ruleKey = 'rule.key'): RuleViolation
    {
        return new RuleViolation(
            message: 'Something failed',
            file: '/src/Order.php',
            line: 10,
            className: 'App\\Domain\\Order',
            layer: 'Domain',
            ruleKey: $ruleKey,
        );
    }
}
