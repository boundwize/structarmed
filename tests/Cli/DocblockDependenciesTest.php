<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Cli;

use Boundwize\StructArmed\Analyser\Analyser;
use Boundwize\StructArmed\Analyser\AnalyserOptions;
use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeCollector;
use Boundwize\StructArmed\Analyser\Extract\AnalysisNodeExtractor;
use Boundwize\StructArmed\Analyser\Parallel\AnalysisNodeWorker;
use Boundwize\StructArmed\Analyser\Parallel\ParallelAnalysisNodeExtractor;
use Boundwize\StructArmed\Analyser\PhpDoc\SimplePhpDocParser;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Cache\AnalysisCacheMetadataFactory;
use Boundwize\StructArmed\Cache\AnalysisResultCache;
use Boundwize\StructArmed\Cache\CachePathFactory;
use Boundwize\StructArmed\Cli\AnalyseCommand;
use Boundwize\StructArmed\Composer\ComposerJsonProvider;
use Boundwize\StructArmed\Progress\ProgressHandlerInterface;
use Boundwize\StructArmed\Rule\Rules\Class_\ExtendedClassMustBeAbstractOrInstantiatedRule;
use Boundwize\StructArmed\Rule\Rules\Class_\MustBeUsedInterfaceRule;
use Boundwize\StructArmed\Rule\Rules\Layer\MayNotDependOnRule;
use Boundwize\StructArmed\Rule\Rules\Usage\MayNotUseClassRule;
use Boundwize\StructArmed\Rule\Rules\Usage\MayNotUseNamespaceRule;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_map;
use function dirname;
use function file_put_contents;
use function glob;
use function is_dir;
use function iterator_to_array;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function preg_match_all;
use function sort;
use function sprintf;
use function str_replace;
use function touch;
use function unlink;

/**
 * Architecture::withDocblockDependencies() from the config down to the
 * reported violations, in every runner and cache state.
 */
#[CoversClass(AnalyseCommand::class)]
#[CoversClass(Analyser::class)]
#[CoversClass(AnalysisCacheMetadataFactory::class)]
#[CoversClass(AnalysisNodeCollector::class)]
#[CoversClass(AnalysisNodeExtractor::class)]
#[CoversClass(AnalysisNodeWorker::class)]
#[CoversClass(AnalysisResultCache::class)]
#[CoversClass(Architecture::class)]
#[CoversClass(ParallelAnalysisNodeExtractor::class)]
#[CoversClass(SimplePhpDocParser::class)]
final class DocblockDependenciesTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    private const SERVICE = <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Domain;

final class Service
{
    /**
     * @param \App\Infrastructure\UserRecord $first
     * @param \App\Infrastructure\UserRecord|\App\Infrastructure\Contract $second
     * @return list<\App\Infrastructure\UserRecord> Not \App\Infrastructure\AdminRecord
     */
    public function users(mixed $first, mixed $second): array
    {
        return [$first, $second];
    }
}

PHP;

    private const USER_VIOLATION = 'Class [App\Domain\Service] in layer [Domain] must not depend on'
        . ' [App\Infrastructure\UserRecord] which belongs to layer [Infrastructure]';

    private const ADMIN_VIOLATION = 'Class [App\Domain\Service] in layer [Domain] must not depend on'
        . ' [App\Infrastructure\AdminRecord] which belongs to layer [Infrastructure]';

    private const CONTRACT_VIOLATION = 'Class [App\Domain\Service] in layer [Domain] must not depend on'
        . ' [App\Infrastructure\Contract] which belongs to layer [Infrastructure]';

    private const NATIVE_VIOLATION = 'Class [App\Domain\Native] in layer [Domain] must not depend on'
        . ' [App\Infrastructure\UserRecord] which belongs to layer [Infrastructure]';

    private int $analysedFileCount = 0;

    public function testExistingRulesSeeDocblockDependenciesInEveryRunner(): void
    {
        $basePath = $this->makeProject();
        $native   = [
            'depend: ' . self::NATIVE_VIOLATION,
            'extended: Extended class [App\Infrastructure\BaseRecord] must be declared abstract or instantiated',
            'ruleset.Domain: ' . self::NATIVE_VIOLATION,
            'use_class: Class [App\Domain\Native] must not use [App\Infrastructure\UserRecord]',
            'use_namespace: Class [App\Domain\Native] must not use namespace [App\Infrastructure]',
        ];
        $disabled = [
            ...$native,
            'interface: Interface [App\Infrastructure\Contract] must be implemented by a class,'
                . ' extended by another interface, or referenced as a dependency',
        ];
        // The interface is referenced now; the extended class is still never instantiated.
        $enabled = [
            ...$native,
            'depend: ' . self::CONTRACT_VIOLATION,
            'depend: ' . self::USER_VIOLATION,
            'ruleset.Domain: ' . self::CONTRACT_VIOLATION,
            'ruleset.Domain: ' . self::USER_VIOLATION,
            'use_class: Class [App\Domain\Service] must not use [App\Infrastructure\UserRecord]',
            'use_namespace: Class [App\Domain\Service] must not use namespace [App\Infrastructure]',
        ];

        sort($disabled);
        sort($enabled);

        $runners = [
            'sequential'     => [AnalyserOptions::sequential(), []],
            'forked workers' => [AnalyserOptions::parallel(2), []],
            "exec'd workers" => [AnalyserOptions::parallel(2), ['pcntl_fork']],
        ];

        foreach ($runners as $runner => [$analyserOptions, $missingFunctions]) {
            $GLOBALS['mock_missing_functions'] = $missingFunctions;

            try {
                $this->assertSame(
                    $disabled,
                    $this->violations($basePath, $this->architecture(false), $analyserOptions),
                    $runner
                );
                $this->assertSame(
                    $disabled,
                    $this->violations(
                        $basePath,
                        $this->architecture(true)->withDocblockDependencies(false),
                        $analyserOptions
                    ),
                    $runner
                );
                $this->assertSame(
                    $enabled,
                    $this->violations($basePath, $this->architecture(true), $analyserOptions),
                    $runner
                );
            } finally {
                $GLOBALS['mock_missing_functions'] = [];
            }
        }

        // Class-level and path skips apply to a docblock dependency like to any other.
        $skipped = $this->architecture(true)
            ->skipClassViolation('App\Domain\Service', 'App\Infrastructure\Contract')
            ->skip(['depend' => ['src/Domain/Service.php'], 'use_class', 'use_namespace', 'extended']);

        $this->assertSame(
            [
                'depend: ' . self::NATIVE_VIOLATION,
                'ruleset.Domain: ' . self::NATIVE_VIOLATION,
                'ruleset.Domain: ' . self::USER_VIOLATION,
            ],
            $this->violations($basePath, $skipped, AnalyserOptions::sequential())
        );
        $this->assertSame(
            ['depend: ' . self::NATIVE_VIOLATION, 'ruleset.Domain: ' . self::NATIVE_VIOLATION],
            $this->violations(
                $basePath,
                $skipped->skipPathsForRuleset('src/Domain/Service.php'),
                AnalyserOptions::sequential()
            )
        );
    }

    public function testCachedResultsFollowTheEffectiveOption(): void
    {
        $basePath = $this->makeProject();
        $enabled  = $basePath . '/enabled';
        $service  = $basePath . '/src/Domain/Service.php';
        $off      = [self::NATIVE_VIOLATION];
        $on       = [self::NATIVE_VIOLATION, self::CONTRACT_VIOLATION, self::USER_VIOLATION];

        foreach ([['--no-cache'], ['--no-cache', '--disable-parallel']] as $arguments) {
            $this->assertSame($off, $this->analyse($basePath, $arguments));

            touch($enabled);

            $this->assertSame($on, $this->analyse($basePath, $arguments));

            unlink($enabled);
        }

        // [violations, files parsed]: neither the cached violations nor a
        // file's cached nodes are reused in the other mode.
        $this->assertSame([$off, 6], [$this->analyse($basePath), $this->analysedFileCount]);
        $this->assertSame([$off, 0], [$this->analyse($basePath), $this->analysedFileCount]);

        touch($enabled);

        $this->assertSame([$on, 6], [$this->analyse($basePath), $this->analysedFileCount]);
        $this->assertSame([$on, 0], [$this->analyse($basePath), $this->analysedFileCount]);

        // A docblock-only change is a change of that file alone.
        file_put_contents($service, str_replace(
            ['list<\App\Infrastructure\UserRecord> Not', '\App\Infrastructure\UserRecord'],
            ['list<\App\Infrastructure\AdminRecord> Not', '\App\Unlayered\Record'],
            self::SERVICE
        ));

        $changed = [self::NATIVE_VIOLATION, self::ADMIN_VIOLATION, self::CONTRACT_VIOLATION];

        $this->assertSame([$changed, 1], [$this->analyse($basePath), $this->analysedFileCount]);

        // Unreadable payloads are parsed again.
        $payloads = (array) glob(CachePathFactory::getPath(null, $basePath) . '/analysis-nodes-*');

        $this->assertCount(6, $payloads);

        foreach ($payloads as $payload) {
            file_put_contents((string) $payload, '{');
        }

        file_put_contents($service, self::SERVICE);

        $this->assertSame([$on, 6], [$this->analyse($basePath, ['--disable-parallel']), $this->analysedFileCount]);

        unlink($enabled);

        $this->assertSame([$off, 6], [$this->analyse($basePath), $this->analysedFileCount]);
        $this->assertSame([$off, 0], [$this->analyse($basePath), $this->analysedFileCount]);

        // The imported file is part of the config, so changing it starts over.
        file_put_contents($basePath . '/docblock.php', sprintf(self::IMPORTED_CONFIG, 'true'));

        $this->assertSame([$on, 6], [$this->analyse($basePath), $this->analysedFileCount]);

        // A baseline holds a docblock dependency violation like any other.
        $this->analyse($basePath, ['--generate-baseline=' . $basePath . '/baseline.php']);
        file_put_contents($basePath . '/docblock.php', sprintf(
            self::IMPORTED_CONFIG,
            "true)->baseline(__DIR__ . '/baseline.php'"
        ));

        $this->assertSame([], $this->analyse($basePath));
    }

    private const IMPORTED_CONFIG = <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return static function (Architecture $architecture): void {
    $architecture->withDocblockDependencies(%s);
};

PHP;

    private function architecture(bool $withDocblockDependencies): Architecture
    {
        return Architecture::define()
            ->withDocblockDependencies($withDocblockDependencies)
            ->layer('Domain', 'src/Domain/')
            ->layer('Infrastructure', 'src/Infrastructure/')
            ->ruleset(['Domain' => []])
            ->rule('depend', new MayNotDependOnRule('Domain', 'Infrastructure'))
            ->rule('use_class', new MayNotUseClassRule('Domain', 'App\Infrastructure\UserRecord'))
            ->rule('use_namespace', new MayNotUseNamespaceRule('Domain', 'App\Infrastructure'))
            ->rule('interface', new MustBeUsedInterfaceRule('Infrastructure'))
            ->rule('extended', new ExtendedClassMustBeAbstractOrInstantiatedRule('Infrastructure'));
    }

    /** @return list<string> */
    private function violations(string $basePath, Architecture $architecture, AnalyserOptions $analyserOptions): array
    {
        $violations = array_map(
            static fn (RuleViolation $ruleViolation): string => sprintf(
                '%s: %s',
                $ruleViolation->ruleKey,
                $ruleViolation->message
            ),
            iterator_to_array((new Analyser($basePath))->analyse($architecture, [], null, $analyserOptions), false)
        );

        sort($violations);

        return $violations;
    }

    private function makeProject(): string
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-docblock-dependencies');
        $files    = [
            'composer.json'                      => '{"autoload":{"psr-4":{"App\\\\":"src/"}}}',
            'docblock.php'                       => sprintf(self::IMPORTED_CONFIG, "is_file(__DIR__ . '/enabled')"),
            'structarmed.php'                    => <<<'PHP'
<?php

declare(strict_types=1);

use Boundwize\StructArmed\Architecture;

return Architecture::define()
    ->import(__DIR__ . '/docblock.php')
    ->layer('Domain', 'src/Domain/')
    ->layer('Infrastructure', 'src/Infrastructure/')
    ->ruleset(['Domain' => []]);

PHP,
            'src/Domain/Service.php'             => self::SERVICE,
            'src/Domain/Native.php'              => <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Domain;

use App\Infrastructure\UserRecord;

final class Native
{
    /** @return \App\Infrastructure\UserRecord */
    public function user(UserRecord $userRecord): UserRecord
    {
        return $userRecord;
    }
}

PHP,
            'src/Infrastructure/BaseRecord.php'  => <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Infrastructure;

class BaseRecord
{
}

PHP,
            'src/Infrastructure/UserRecord.php'  => <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Infrastructure;

final class UserRecord extends BaseRecord
{
    /** @return \App\Infrastructure\BaseRecord */
    public function base(): static
    {
        return $this;
    }
}

PHP,
            'src/Infrastructure/AdminRecord.php' => <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Infrastructure;

final class AdminRecord
{
}

PHP,
            'src/Infrastructure/Contract.php'    => <<<'PHP'
<?php

declare(strict_types=1);

namespace App\Infrastructure;

interface Contract
{
}

PHP,
        ];

        foreach ($files as $file => $contents) {
            $path = $basePath . '/' . $file;

            if (! is_dir(dirname($path))) {
                mkdir(dirname($path), 0777, true);
            }

            file_put_contents($path, $contents);
        }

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

        $violations = $matches[0];

        sort($violations);

        return $violations;
    }
}
