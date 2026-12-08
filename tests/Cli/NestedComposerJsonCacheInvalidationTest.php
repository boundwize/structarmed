<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Cli;

use Boundwize\StructArmed\Cache\AnalysisResultCache;
use Boundwize\StructArmed\Cli\AnalyseCommand;
use Boundwize\StructArmed\Composer\ComposerJsonProvider;
use Boundwize\StructArmed\Progress\ProgressHandlerInterface;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function file_put_contents;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function preg_match_all;
use function unlink;

/**
 * The nearest composer.json of a file decides its PSR-4 class name, so cached
 * violations depend on every composer.json probed on the way up, including
 * the ones that did not exist yet.
 */
#[CoversClass(AnalyseCommand::class)]
#[CoversClass(AnalysisResultCache::class)]
#[CoversClass(ComposerJsonProvider::class)]
final class NestedComposerJsonCacheInvalidationTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    private const BILLING_COMPOSER_JSON = <<<'JSON'
{
    "autoload": {
        "psr-4": {
            "Billing\\": "src/"
        }
    }
}
JSON;

    private const ROOT_VIOLATION = 'Class [Billing\Invoice] must match PSR-4 class [App\billing\src\Invoice]';

    private int $analysedFileCount = 0;

    public function testCreatedModifiedAndDeletedNestedComposerJsonInvalidatesCachedViolations(): void
    {
        $basePath     = $this->makeProject();
        $composerFile = $basePath . '/packages/billing/composer.json';

        $this->assertSame([self::ROOT_VIOLATION], $this->analyse($basePath));
        $this->assertSame([self::ROOT_VIOLATION], $this->analyse($basePath));

        file_put_contents($composerFile, self::BILLING_COMPOSER_JSON);

        $this->assertSame([], $this->analyse($basePath));
        $this->assertSame([], $this->analyse($basePath));

        file_put_contents($composerFile, <<<'JSON'
{
    "autoload": {
        "psr-4": {
            "Invoicing\\": "src/"
        }
    }
}
JSON);

        $this->assertSame(
            ['Class [Billing\Invoice] must match PSR-4 class [Invoicing\Invoice]'],
            $this->analyse($basePath)
        );

        unlink($composerFile);

        $this->assertSame([self::ROOT_VIOLATION], $this->analyse($basePath));

        // the deleted file is a missing candidate again
        file_put_contents($composerFile, self::BILLING_COMPOSER_JSON);

        $this->assertSame([], $this->analyse($basePath));
    }

    public function testCloserNestedComposerJsonInvalidatesViolationsOfAncestorNestedComposerJson(): void
    {
        $basePath = $this->makeProject();
        file_put_contents($basePath . '/packages/composer.json', <<<'JSON'
{
    "autoload": {
        "psr-4": {
            "Packages\\": "billing/src/"
        }
    }
}
JSON);

        $ancestorViolation = 'Class [Billing\Invoice] must match PSR-4 class [Packages\Invoice]';

        $this->assertSame([$ancestorViolation], $this->analyse($basePath));
        $this->assertSame([$ancestorViolation], $this->analyse($basePath));

        file_put_contents($basePath . '/packages/billing/composer.json', self::BILLING_COMPOSER_JSON);

        $this->assertSame([], $this->analyse($basePath));
    }

    public function testExplicitPathAndFullProjectMatchWithAndWithoutCacheWithoutCountingMissingCandidates(): void
    {
        $basePath     = $this->makeProject();
        $composerFile = $basePath . '/packages/billing/composer.json';
        $scanPath     = 'packages/billing/src';

        foreach ([[self::ROOT_VIOLATION], []] as $expected) {
            foreach ([[], [$scanPath]] as $scanPaths) {
                $this->assertSame($expected, $this->analyse($basePath, [...$scanPaths, '--no-cache']));
                // only Invoice.php: a missing composer.json candidate is a cache dependency, not an analysed file
                $this->assertSame(1, $this->analysedFileCount);

                // populates the cache on the first stage, must not serve a stale payload on the second
                $this->assertSame($expected, $this->analyse($basePath, $scanPaths));
                $this->assertSame($expected, $this->analyse($basePath, $scanPaths));
            }

            file_put_contents($composerFile, self::BILLING_COMPOSER_JSON);
        }
    }

    private function makeProject(): string
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-nested-composer');
        mkdir($basePath . '/packages/billing/src', 0777, true);

        file_put_contents($basePath . '/composer.json', <<<'JSON'
{
    "autoload": {
        "psr-4": {
            "App\\": "packages/"
        }
    }
}
JSON);
        file_put_contents($basePath . '/packages/billing/src/Invoice.php', <<<'PHP'
<?php

declare(strict_types=1);

namespace Billing;

final class Invoice
{
}

PHP);
        file_put_contents($basePath . '/structarmed.php', <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\Composer\Psr4NamespaceRule;

return Architecture::define()
    ->layer('Packages', 'packages/')
    ->rule('packages.classes.must_match_composer', new Psr4NamespaceRule('Packages'));

PHP);

        return $basePath;
    }

    /**
     * @phpstan-impure every call analyses the project again and may rewrite its cache
     * @param list<string> $arguments
     * @return list<string>
     */
    private function analyse(string $basePath, array $arguments = []): array
    {
        $progress = new class implements ProgressHandlerInterface {
            public int $total = 0;

            public function start(int $total): void
            {
                $this->total = $total;
            }

            public function advance(string $file): void
            {
            }

            public function finish(): void
            {
            }
        };

        // every CLI run is its own process, so it starts without the composer.json memo
        (new ComposerJsonProvider())->clear();

        ob_start();
        (new AnalyseCommand($progress))->run(
            [...$arguments, '--config=' . $basePath . '/structarmed.php'],
            $basePath
        );
        $output = (string) ob_get_clean();

        $this->analysedFileCount = $progress->total;

        preg_match_all('/Class \[[^\n]+\]/', $output, $matches);

        return $matches[0];
    }
}
