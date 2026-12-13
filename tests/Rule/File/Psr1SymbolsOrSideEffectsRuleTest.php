<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Rule\File;

use Boundwize\StructArmed\Analyser\Capture\FileAnalysisProvider;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\File\PhpFileFinder;
use Boundwize\StructArmed\Rule\Rules\File\Psr1SymbolsOrSideEffectsRule;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Tests\Support\FileAnalysisRuleEvaluationTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function basename;
use function bin2hex;
use function file_put_contents;
use function ksort;
use function mkdir;
use function random_bytes;
use function rmdir;
use function sys_get_temp_dir;
use function unlink;

#[CoversClass(PhpFileFinder::class)]
#[CoversClass(Psr1SymbolsOrSideEffectsRule::class)]
final class Psr1SymbolsOrSideEffectsRuleTest extends TestCase
{
    use FileAnalysisRuleEvaluationTrait;

    public function testEvaluatesFilesFromProviderScope(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            $file = $basePath . '/src/Foo.php';
            file_put_contents($file, "<?php\necho 'side effect';\nclass Foo {}\n");

            $analysis = (new FileAnalysisProvider())->analyse($file);
            $provider = FileAnalysisProvider::forScope([$file => $analysis], [$file]);

            $violations = (new Psr1SymbolsOrSideEffectsRule(['src/']))->evaluateFileAnalyses(
                $basePath,
                Architecture::define(),
                $provider->analyses(),
            );

            $this->assertCount(1, $violations);
            $this->assertSame(2, $violations[0]->line);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testViolatesFileWithSymbolsAndSideEffects(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents($basePath . '/src/Foo.php', "<?php\nini_set('memory_limit', '1G');\nclass Foo {}\n");

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertCount(1, $violations);
            $this->assertSame(2, $violations[0]->line);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testPassesFunctionExistsGuardedConditionalDeclaration(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                <<<'PHP'
                <?php
                if (! function_exists('foo')) {
                    function foo() {}
                }
                PHP
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertSame([], $violations);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testViolatesSideEffectInsideDeclareBlockNextToSymbol(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                "<?php\n\ndeclare(ticks=1) {\n    echo 'side effect';\n}\n\nfinal class Foo {}\n"
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertCount(1, $violations);
            $this->assertSame(4, $violations[0]->line);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testPassesParseErrorsAndFilesWithOnlySideEffects(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents($basePath . '/src/Broken.php', "<?php\nclass Broken {\n");
            file_put_contents($basePath . '/src/SideEffect.php', "<?php\nini_set('memory_limit', '1G');\n");

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertSame([], $violations);
        } finally {
            unlink($basePath . '/src/Broken.php');
            unlink($basePath . '/src/SideEffect.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testViolatesNamespacedFileWithSymbolsAndSideEffects(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                "<?php\nnamespace App;\nuse DateTimeImmutable;\necho 'x';\nclass Foo {}\n"
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertCount(1, $violations);
            $this->assertSame(4, $violations[0]->line);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testPassesFileWithNamespaceConstantAndClass(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                <<<'PHP'
                <?php

                namespace App;

                const VERSION = '1.0';

                final class Foo {}
                PHP
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertSame([], $violations);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testPassesDefineConstantNextToClass(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                "<?php\ndefine('APP_VERSION', '1.2.3');\nclass Bootstrap {}\n"
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertSame([], $violations);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testPassesFullyQualifiedDefineConstantNextToClass(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                <<<'PHP'
                <?php

                namespace App;

                \define('APP_VERSION', '1.2.3');

                class Bootstrap {}
                PHP
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertSame([], $violations);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testPassesInvokedPartialDefineConstantNextToClass(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                <<<'PHP'
                <?php

                namespace App;

                use function define as declareConstant;

                define('APP_ENV', ?)('production');
                declareConstant('APP_DEBUG', ?)(false);
                '1.2.3' |> \define('APP_VERSION', ?);
                defined('APP_NAME') || define(...)('APP_NAME', 'app');

                class Bootstrap {}
                PHP
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertSame([], $violations);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testViolatesInvokedPartialDefineConstantNextToSideEffect(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                <<<'PHP'
                <?php

                define('APP_ENV', ?)('production');

                echo APP_ENV;
                PHP
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertCount(1, $violations);
            $this->assertSame(5, $violations[0]->line);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testViolatesInvokedPartialDefineWithEffectfulArgumentNextToClass(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                <<<'PHP'
                <?php

                class Bootstrap {}

                define('APP_CONFIG', ?)(include 'config.php');
                PHP
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertCount(1, $violations);
            $this->assertSame(5, $violations[0]->line);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testViolatesUninvokedPartialDefineNextToClass(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                <<<'PHP'
                <?php

                class Bootstrap {}

                define('APP_ENV', ?)(?);
                PHP
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertCount(1, $violations);
            $this->assertSame(5, $violations[0]->line);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testViolatesImportedDefineFunctionNextToClass(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                <<<'PHP'
                <?php

                namespace App;

                use function Vendor\define;

                final class Service
                {
                }

                define('FOO', 'bar');
                PHP
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertCount(1, $violations);
            $this->assertSame(11, $violations[0]->line);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testViolatesNamespacedDefineFunctionDeclaredInFileNextToClass(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                <<<'PHP'
                <?php

                namespace App;

                function define(string $name, mixed $value): void
                {
                }

                final class Service
                {
                }

                define('FOO', 'bar');
                PHP
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertCount(1, $violations);
            $this->assertSame(13, $violations[0]->line);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testPassesDefinedGuardedDefineNextToClass(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                "<?php\nif (! defined('APP_VERSION')) {\n    define('APP_VERSION', '1.2.3');\n}\nclass Bootstrap {}\n"
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertSame([], $violations);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testPassesDefinedOrDefineShortCircuitNextToClass(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                <<<'PHP'
                <?php
                defined('APP_VERSION') || define('APP_VERSION', '1.2.3');
                class Bootstrap {}
                PHP
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertSame([], $violations);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testPassesNotDefinedAndDefineShortCircuitNextToClass(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                <<<'PHP'
                <?php
                ! defined('APP_VERSION') && define('APP_VERSION', '1.2.3');
                class Bootstrap {}
                PHP
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertSame([], $violations);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testViolatesDefinedOrDefineShortCircuitWithSideEffect(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                <<<'PHP'
                <?php
                defined('APP_VERSION') || define('APP_VERSION', '1.2.3');
                echo 'x';
                class Bootstrap {}
                PHP
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertCount(1, $violations);
            $this->assertSame(3, $violations[0]->line);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testViolatesEchoNextToDefineAndClass(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                "<?php\ndefine('APP_VERSION', '1.2.3');\necho 'x';\nclass Bootstrap {}\n"
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertCount(1, $violations);
            $this->assertSame(3, $violations[0]->line);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testViolatesDefineWithSideEffectArgumentNextToClass(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                "<?php\ndefine('APP_CONFIG', include 'config.php');\nclass Bootstrap {}\n"
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertCount(1, $violations);
            $this->assertSame(2, $violations[0]->line);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testViolatesDefineMixedWithSideEffectCall(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                "<?php\ndefine('APP_VERSION', '1.2.3');\nsession_start();\n"
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertCount(1, $violations);
            $this->assertSame(3, $violations[0]->line);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testViolatesConditionalSideEffectNextToSymbol(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                <<<'PHP'
                <?php
                if (true) {
                    echo 'x';
                }
                class Foo {}
                PHP
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertCount(1, $violations);
            $this->assertSame(3, $violations[0]->line);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testViolatesSideEffectInConditionalExpressionNextToDeclaration(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                <<<'PHP'
                <?php
                if (include 'bootstrap.php') {
                    class Foo {}
                }
                PHP
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertCount(1, $violations);
            $this->assertSame(2, $violations[0]->line);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testViolatesGeneralizedExitAndDieCallInConditionNextToDeclaration(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/exit.php',
                <<<'PHP'
                <?php
                if ($enabled || exit(status: 1)) {
                    function helper(): void
                    {
                    }
                }
                PHP
            );
            file_put_contents(
                $basePath . '/src/die.php',
                <<<'PHP'
                <?php
                if ($enabled
                    || die(status: 1)) {
                    function helper(): void
                    {
                    }
                }
                PHP
            );
            file_put_contents(
                $basePath . '/src/callable.php',
                <<<'PHP'
                <?php
                if ($enabled || exit(...)) {
                    function helper(): void
                    {
                    }
                }
                PHP
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $linesByFile = [];
            foreach ($violations as $violation) {
                $linesByFile[basename($violation->file)] = $violation->line;
            }

            ksort($linesByFile);

            $this->assertSame(['die.php' => 3, 'exit.php' => 2], $linesByFile);
        } finally {
            unlink($basePath . '/src/exit.php');
            unlink($basePath . '/src/die.php');
            unlink($basePath . '/src/callable.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testPassesIfElseConditionalDeclarationNextToSymbol(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                "<?php\nif (true) {\n    class One {}\n} else {\n    class Two {}\n}\nclass Foo {}\n"
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertSame([], $violations);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testViolatesIfElseConditionalDeclarationWithTopLevelSideEffect(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                <<<'PHP_WRAP'
                <?php
                if (PHP_VERSION_ID >= 80400) {
                    function modern(): void {}
                } else {
                    function legacy(): void {}
                }
                echo 'boot';
                PHP_WRAP
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertCount(1, $violations);
            $this->assertSame(7, $violations[0]->line);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testViolatesIfElseWithSideEffectInBranchNextToSymbolDeclaration(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents(
                $basePath . '/src/Foo.php',
                <<<'PHP_WRAP'
                <?php
                function always(): void {}
                if (PHP_VERSION_ID >= 80400) {
                    function modern(): void {}
                } else {
                    echo 'legacy';
                }
                PHP_WRAP
            );

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertCount(1, $violations);
            $this->assertSame(6, $violations[0]->line);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testSkipsFileMatchingAbsoluteSkipPath(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents($basePath . '/src/Foo.php', "<?php\nini_set('memory_limit', '1G');\nclass Foo {}\n");

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define(),
                [$basePath . '/src']
            );

            $this->assertSame([], $violations);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testSkipsFileMatchingGlobSkipPath(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents($basePath . '/src/Foo.php', "<?php\nini_set('memory_limit', '1G');\nclass Foo {}\n");

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define(),
                ['src/*.php']
            );

            $this->assertSame([], $violations);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testDoesNotSkipFileWhenSkipPathDoesNotMatch(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents($basePath . '/src/Foo.php', "<?php\nini_set('memory_limit', '1G');\nclass Foo {}\n");

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define(),
                ['tests']
            );

            $this->assertCount(1, $violations);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testSkipsFileMatchingRelativeSkipPath(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents($basePath . '/src/Foo.php', "<?php\nini_set('memory_limit', '1G');\nclass Foo {}\n");

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define(),
                ['src']
            );

            $this->assertSame([], $violations);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testEvaluateProjectReturnsFirstViolation(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents($basePath . '/src/Foo.php', "<?php\nini_set('memory_limit', '1G');\nclass Foo {}\n");

            $violation = $this->firstFileRuleViolation(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertInstanceOf(RuleViolation::class, $violation);
            $this->assertStringContainsString('Foo.php', $violation->message);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testReturnsAllViolationsWhenMultipleFilesViolate(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents($basePath . '/src/Foo.php', "<?php\nini_set('memory_limit', '1G');\nclass Foo {}\n");
            file_put_contents($basePath . '/src/Bar.php', "<?php\nini_set('display_errors', '1');\nclass Bar {}\n");

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule(['src/']),
                $basePath,
                Architecture::define()
            );

            $this->assertCount(2, $violations);
        } finally {
            unlink($basePath . '/src/Foo.php');
            unlink($basePath . '/src/Bar.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    public function testAbsoluteSourcePathIsNotPrefixedWithBasePath(): void
    {
        $basePath = $this->makeTempDir();

        try {
            mkdir($basePath . '/src');
            file_put_contents($basePath . '/src/Foo.php', "<?php\nini_set('memory_limit', '1G');\nclass Foo {}\n");

            $violations = $this->evaluateFileRule(
                new Psr1SymbolsOrSideEffectsRule([$basePath . '/src']),
                '/some/unrelated/base',
                Architecture::define(),
                scanPath: $basePath,
            );

            $this->assertCount(1, $violations);
        } finally {
            unlink($basePath . '/src/Foo.php');
            rmdir($basePath . '/src');
            rmdir($basePath);
        }
    }

    private function makeTempDir(): string
    {
        $path = sys_get_temp_dir() . '/structarmed-psr1-' . bin2hex(random_bytes(6));
        mkdir($path);

        return $path;
    }
}
