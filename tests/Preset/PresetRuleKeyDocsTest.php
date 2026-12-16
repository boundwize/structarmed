<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Preset;

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Preset\Preset;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

use function file_get_contents;
use function sprintf;
use function strrchr;
use function substr;

#[CoversNothing]
final class PresetRuleKeyDocsTest extends TestCase
{
    public function testEveryBuiltInPresetRuleKeyIsALinkTargetInAvailableRulesDocs(): void
    {
        $architecture = Architecture::define()->withPresets(
            Preset::PER(),
            Preset::PSR15(),
            Preset::MVC(),
            Preset::DDD(),
            Preset::YAGNI(),
            Preset::CODEQUALITY(),
            Preset::STABILITY(),
            Preset::ENUM(),
            Preset::SOLID(),
            Preset::KISS(),
        );

        $docs = (string) file_get_contents(__DIR__ . '/../../docs/available-rules.md');

        foreach ($architecture->getRules() as $ruleKey => $rule) {
            $ruleClass = substr((string) strrchr($rule::class, '\\'), 1);

            $this->assertStringContainsString(
                sprintf('| <a id="%1$s"></a>`%1$s` |', $ruleKey),
                $docs,
                sprintf('Rule key "%s" must be a link target in docs/available-rules.md', $ruleKey)
            );
            $this->assertStringContainsString(
                sprintf('| <a id="%1$s"></a>`%1$s` | `new %1$s(', $ruleClass),
                $docs,
                sprintf('Rule class "%s" must be a link target in docs/available-rules.md', $ruleClass)
            );
        }
    }
}
