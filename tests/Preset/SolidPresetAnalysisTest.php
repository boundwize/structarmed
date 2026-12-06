<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Preset;

use Boundwize\StructArmed\Analyser\Analyser;
use Boundwize\StructArmed\Analyser\AnalyserOptions;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Cache\AnalysisResultCache;
use Boundwize\StructArmed\Cache\FileHashProvider;
use Boundwize\StructArmed\Preset\Preset;
use Boundwize\StructArmed\Preset\Presets\SolidPreset;
use Boundwize\StructArmed\Rule\Rules\Class_\OverriddenMethodMustPreserveParameterNamesRule;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function basename;
use function dirname;
use function file_put_contents;
use function is_dir;
use function ksort;
use function mkdir;
use function sort;
use function sprintf;
use function str_replace;

#[CoversClass(SolidPreset::class)]
#[CoversClass(OverriddenMethodMustPreserveParameterNamesRule::class)]
final class SolidPresetAnalysisTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    private const REPOSITORY_INTERFACE = <<<'PHP'
        <?php

        namespace App;

        interface RepositoryInterface
        {
            public function find(int $id, bool $lock = false): object;

            public function all(string ...$types): array;

            public static function create(array &$row): static;
        }

        PHP;

    private const EXPECTED = [
        'solid.class.max_dependency_count: UserService.php:5 '
        . 'Class [App\UserService] has 3 constructor dependencies, maximum allowed is 2',
        'solid.class.max_exposed_method_count: UserRepository.php:5 '
        . 'Class [App\UserRepository] has 5 public and protected methods, maximum allowed is 3',
        'solid.class.max_exposed_method_count: UserService.php:5 '
        . 'Class [App\UserService] has 4 public and protected methods, maximum allowed is 3',
        'solid.class.must_be_final: UserService.php:5 Class [App\UserService] must be declared final [fixable]',
        'solid.interface.max_method_count: RepositoryInterface.php:5 '
        . 'Interface [App\RepositoryInterface] has 3 methods, maximum allowed is 2',
        'solid.method.must_preserve_parameter_names: Status.php:9 Method [App\Status::label()] must preserve '
        . 'parameter name [$locale] from [App\HasLabel::label()], but declares [$language]',
        'solid.method.must_preserve_parameter_names: UserRepository.php:10 Method [App\UserRepository::find()] must '
        . 'preserve parameter name [$id] from [App\RepositoryInterface::find()], but declares [$userId]',
        'solid.method.must_preserve_parameter_names: UserRepository.php:20 Method [App\UserRepository::create()] '
        . 'must preserve parameter name [$row] from [App\RepositoryInterface::create()], but declares [$data]',
    ];

    public function testReportsIdenticalViolationsAcrossRunnersAndCacheStates(): void
    {
        $basePath     = $this->makeProject();
        $architecture = $this->solidArchitecture();

        foreach ([AnalyserOptions::sequential(), AnalyserOptions::parallel(2)] as $analyserOptions) {
            $mode = 'workers: ' . $analyserOptions->workerCount;

            // No cache
            $this->assertSame(
                self::EXPECTED,
                $this->violations(new Analyser($basePath), $architecture, $analyserOptions),
                $mode
            );

            // Cold cache, then warm cache
            $analyser = $this->cachedAnalyser($basePath, 'cache-' . $analyserOptions->workerCount);

            $cold = $this->violations($analyser, $architecture, $analyserOptions);
            $warm = $this->violations($analyser, $architecture, $analyserOptions);

            $this->assertSame(self::EXPECTED, $cold, $mode);
            $this->assertSame($cold, $warm, $mode);
        }
    }

    public function testEnablingAndDisablingSolidOnAFilledCacheAndRenamingParametersUpdateTheViolations(): void
    {
        $basePath       = $this->makeProject();
        $withoutSolid   = Architecture::define()->withPreset(Preset::CODEQUALITY(sourcePaths: ['src/']));
        $withSolid      = Architecture::define()->withPresets(
            Preset::CODEQUALITY(sourcePaths: ['src/']),
            Preset::SOLID(
                maxExposedMethodCount: 3,
                maxInterfaceMethodCount: 2,
                maxDependencyCount: 2,
                sourcePaths: ['src/'],
            ),
        );
        $skippedSolid   = $this->solidArchitecture()->skipRules([
            SolidPreset::CLASS_MAX_EXPOSED_METHOD_COUNT,
            SolidPreset::CLASS_MUST_BE_FINAL,
            SolidPreset::OVERRIDDEN_METHOD_MUST_PRESERVE_PARAMETER_NAMES,
            SolidPreset::INTERFACE_MAX_METHOD_COUNT,
            SolidPreset::CLASS_MAX_DEPENDENCY_COUNT,
        ]);
        $interfaceFile  = $basePath . '/src/RepositoryInterface.php';
        $repositoryFile = $basePath . '/src/UserRepository.php';

        foreach (
            [
                [AnalyserOptions::sequential(), AnalyserOptions::parallel(2)],
                [AnalyserOptions::parallel(2), AnalyserOptions::sequential()],
            ] as [$filledBy, $readBy]
        ) {
            file_put_contents($interfaceFile, self::REPOSITORY_INTERFACE);
            file_put_contents($repositoryFile, $this->userRepository('$userId'));

            $cacheDirectory = 'cache-' . $filledBy->workerCount;
            $analyser       = $this->cachedAnalyser($basePath, $cacheDirectory);

            // The cache is filled without SOLID, read with it, then read without it again
            $this->assertSame([], $this->violations($analyser, $withoutSolid, $filledBy));
            $this->assertSame(self::EXPECTED, $this->violations($analyser, $withSolid, $readBy));
            $this->assertSame([], $this->violations($analyser, $withoutSolid, $readBy));
            $this->assertSame([], $this->violations($analyser, $skippedSolid, $filledBy));

            // The overriding class follows the contract
            file_put_contents($repositoryFile, $this->userRepository('$id'));

            $expected = self::EXPECTED;
            unset($expected[6]);

            // A file hash is read once per process, so each later run starts from the cache on disk
            $this->assertSame(
                [...$expected],
                $this->violations($this->cachedAnalyser($basePath, $cacheDirectory), $withSolid, $readBy)
            );

            // The contract is renamed instead: only its file changed
            file_put_contents($interfaceFile, str_replace('int $id', 'int $key', self::REPOSITORY_INTERFACE));

            $expected[6] = 'solid.method.must_preserve_parameter_names: UserRepository.php:10 '
                . 'Method [App\UserRepository::find()] must preserve parameter name [$key] from '
                . '[App\RepositoryInterface::find()], but declares [$id]';

            ksort($expected);

            $this->assertSame(
                [...$expected],
                $this->violations($this->cachedAnalyser($basePath, $cacheDirectory), $withSolid, $filledBy)
            );
        }
    }

    private function cachedAnalyser(string $basePath, string $cacheDirectory): Analyser
    {
        return new Analyser(
            $basePath,
            new AnalysisResultCache($basePath, new FileHashProvider(), $cacheDirectory),
            'config'
        );
    }

    private function solidArchitecture(): Architecture
    {
        return Architecture::define()->withPreset(
            Preset::SOLID(
                maxExposedMethodCount: 3,
                maxInterfaceMethodCount: 2,
                maxDependencyCount: 2,
                sourcePaths: ['src/'],
            )
        );
    }

    /** @return list<string> */
    private function violations(Analyser $analyser, Architecture $architecture, AnalyserOptions $analyserOptions): array
    {
        $violations = [];

        /** @var RuleViolation $ruleViolation */
        foreach ($analyser->analyse($architecture, [], null, $analyserOptions) as $ruleViolation) {
            $violations[] = sprintf(
                '%s: %s:%d %s%s',
                $ruleViolation->ruleKey,
                basename($ruleViolation->file),
                $ruleViolation->line,
                $ruleViolation->message,
                $ruleViolation->fixable ? ' [fixable]' : ''
            );
        }

        sort($violations);

        return $violations;
    }

    private function userRepository(string $findParameter): string
    {
        return str_replace('$FIND', $findParameter, <<<'PHP'
            <?php

            namespace App;

            final class UserRepository extends AbstractRepository implements RepositoryInterface
            {
                use FindsByEmail;

                // renamed parameter, plus an additional optional one
                public function find(int $FIND, bool $lock = false, ?string $connection = null): object
                {
                    return new \stdClass();
                }

                public function all(string ...$kinds): array
                {
                    return [];
                }

                public static function create(array &$data): static
                {
                    return new self();
                }

                // not an override: the parent method is private
                private function normalise(array $data): array
                {
                    return $data;
                }

                // not compared: constructors are excluded
                public function __construct(private \PDO $pdo)
                {
                }

                // unresolved contract, outside the scanned paths
                public function count(int $countMode = 0): int
                {
                    return 0;
                }
            }

            PHP);
    }

    private function makeProject(): string
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-solid');
        $files    = [
            'src/RepositoryInterface.php' => self::REPOSITORY_INTERFACE,
            'src/UserRepository.php'      => $this->userRepository('$userId'),
            'src/AbstractRepository.php'  => <<<'PHP'
                <?php

                namespace App;

                abstract class AbstractRepository implements \Countable
                {
                    public function __construct(private object $connection)
                    {
                    }

                    private function normalise(array $row): array
                    {
                        return $row;
                    }
                }

                PHP,
            'src/FindsByEmail.php'        => <<<'PHP'
                <?php

                namespace App;

                // a trait method is not compared with the contracts of the class using it
                trait FindsByEmail
                {
                    public function findByEmail(string $address): object
                    {
                        return new \stdClass();
                    }
                }

                PHP,
            'src/HasLabel.php'            => <<<'PHP'
                <?php

                namespace App;

                interface HasLabel
                {
                    public function label(string $locale): string;
                }

                PHP,
            'src/Status.php'              => <<<'PHP'
                <?php

                namespace App;

                enum Status implements HasLabel
                {
                    case Active;

                    public function label(string $language): string
                    {
                        return $this->name;
                    }
                }

                PHP,
            'src/UserService.php'         => <<<'PHP'
                <?php

                namespace App;

                class UserService
                {
                    public function __construct(private object $one, private object $two, private object $three)
                    {
                    }

                    public function register(): void
                    {
                    }

                    public function rename(): void
                    {
                    }

                    protected static function guard(): void
                    {
                    }

                    private function notify(): void
                    {
                    }
                }

                PHP,
        ];

        foreach ($files as $file => $contents) {
            if (! is_dir(dirname($basePath . '/' . $file))) {
                mkdir(dirname($basePath . '/' . $file), 0777, true);
            }

            file_put_contents($basePath . '/' . $file, $contents);
        }

        return $basePath;
    }
}
