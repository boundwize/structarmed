<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Rule\Composer;

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Composer\Psr4PathResolver;
use Boundwize\StructArmed\Rule\Rules\Composer\Psr4DirectoryExistsRule;
use Boundwize\StructArmed\Rule\Rules\Composer\Psr4EmptyNamespacePrefixRule;
use Boundwize\StructArmed\Rule\Rules\Composer\Psr4RootPathRule;
use Boundwize\StructArmed\Rule\Rules\Composer\Psr4SourcePathsRule;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function file_get_contents;
use function file_put_contents;
use function mkdir;

/**
 * A module may ship its own composer.json (nwidart/laravel-modules,
 * wikimedia/composer-merge-plugin): the nearest one to each source path is read too.
 */
#[CoversClass(Psr4SourcePathsRule::class)]
#[CoversClass(Psr4DirectoryExistsRule::class)]
#[CoversClass(Psr4RootPathRule::class)]
#[CoversClass(Psr4EmptyNamespacePrefixRule::class)]
#[CoversClass(Psr4PathResolver::class)]
final class Psr4NestedComposerJsonTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    public function testSourcePathsRuleReadsNearestNestedComposerJson(): void
    {
        $basePath = $this->makeModularProject(<<<'JSON'
{
    "autoload": {
        "psr-4": {
            "Billing\\": "src/"
        }
    }
}
JSON);
        mkdir($basePath . '/modules/Billing/src/Domain');
        mkdir($basePath . '/modules/Billing/lib');
        mkdir($basePath . '/modules/Shipping/src', 0777, true);

        $architecture        = Architecture::define();
        $psr4SourcePathsRule = new Psr4SourcePathsRule(
            ['src/', 'modules/Billing/src/', $basePath . '/modules/Billing/src/Domain']
        );

        $this->assertNotInstanceOf(
            RuleViolation::class,
            $psr4SourcePathsRule->evaluateProject($basePath, $architecture)
        );

        $psr4SourcePathsRule = new Psr4SourcePathsRule(
            ['modules/Billing/lib', 'modules/Shipping/src', '../outside/src']
        );

        $violation = $psr4SourcePathsRule->evaluateProject($basePath, $architecture);

        $this->assertInstanceOf(RuleViolation::class, $violation);
        $this->assertStringContainsString(
            '[modules/Billing/lib, modules/Shipping/src, ../outside/src]',
            $violation->message
        );
        $this->assertStringNotContainsString('modules', $violation->file);
    }

    public function testProjectRulesReadAndFixNearestNestedComposerJson(): void
    {
        $basePath = $this->makeModularProject(<<<'JSON'
{
    "autoload": {
        "psr-4": {
            "Billing\\": ["src/", "lib/"],
            "": "src/",
            "Billing\\Root\\": "./"
        }
    }
}
JSON);

        $architecture = Architecture::define();
        $sourcePaths  = ['src/', 'modules/Billing/src/', 'modules/Billing/src/'];
        $composerFile = '/modules/Billing/composer.json';

        $psr4DirectoryExistsRule = new Psr4DirectoryExistsRule(sourcePaths: $sourcePaths);
        $violations              = [
            ...$psr4DirectoryExistsRule->evaluateProjectAll($basePath, $architecture),
            ...(new Psr4RootPathRule(sourcePaths: $sourcePaths))->evaluateProjectAll($basePath, $architecture),
            ...(new Psr4EmptyNamespacePrefixRule(sourcePaths: $sourcePaths))
                ->evaluateProjectAll($basePath, $architecture),
        ];

        $this->assertCount(3, $violations);
        $this->assertStringContainsString('[lib]', $violations[0]->message);
        $this->assertStringContainsString('"Billing\Root\"', $violations[1]->message);
        $this->assertStringContainsString('empty namespace prefix', $violations[2]->message);

        foreach ($violations as $violation) {
            $this->assertStringEndsWith($composerFile, $violation->file);
        }

        // Without source paths only the project composer.json is read.
        $this->assertNotInstanceOf(
            RuleViolation::class,
            (new Psr4DirectoryExistsRule())->evaluateProject($basePath, $architecture)
        );
        $this->assertSame([], (new Psr4RootPathRule())->evaluateProjectAll($basePath, $architecture));
        $this->assertSame([], (new Psr4EmptyNamespacePrefixRule())->evaluateProjectAll($basePath, $architecture));

        $this->assertTrue($psr4DirectoryExistsRule->fix($violations[0]));
        $this->assertSame(
            <<<'JSON'
{
    "autoload": {
        "psr-4": {
            "Billing\\": ["src/"],
            "": "src/",
            "Billing\\Root\\": "./"
        }
    }
}
JSON,
            file_get_contents($basePath . $composerFile)
        );
    }

    private function makeModularProject(string $moduleComposerJson): string
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-psr4-nested-composer');
        mkdir($basePath . '/src');
        mkdir($basePath . '/modules/Billing/src', 0777, true);
        file_put_contents($basePath . '/composer.json', <<<'JSON'
{
    "autoload": {
        "psr-4": {
            "App\\": "src/"
        }
    }
}
JSON);
        file_put_contents($basePath . '/modules/Billing/composer.json', $moduleComposerJson);

        return $basePath;
    }
}
