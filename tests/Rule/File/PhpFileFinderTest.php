<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Rule\File;

use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\Rules\File\PhpFileFinder;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use Boundwize\StructArmed\Util\Path;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

use function array_keys;
use function file_put_contents;
use function mkdir;

#[CoversClass(PhpFileFinder::class)]
final class PhpFileFinderTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    public function testFiltersScopeBySourcePathBoundaryAndSkipPathsWithoutDuplicates(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-php-file-finder');
        mkdir($basePath . '/src/Nested', 0777, true);
        mkdir($basePath . '/src-old');
        mkdir($basePath . '/tests');

        foreach (
            [
                '/src/Foo.php',
                '/src/Nested/Bar.php',
                '/src-old/Baz.php',
                '/tests/FooTest.php',
                '/src/composer.json',
            ] as $file
        ) {
            file_put_contents($basePath . $file, '<?php');
        }

        $scopeFiles = [
            $basePath . '/src/Foo.php',
            $basePath . '/src/Nested/Bar.php',
            $basePath . '/src-old/Baz.php',
            $basePath . '/tests/FooTest.php',
            $basePath . '/src/composer.json',
        ];
        $filtered   = $this->filesFromScope(
            new PhpFileFinder(['src/', 'src/Nested/']),
            $basePath,
            Architecture::define(),
            $scopeFiles,
            ['src/Nested/'],
        );

        $this->assertSame([Path::normalise($basePath . '/src/Foo.php', canonicalise: true)], $filtered);
    }

    public function testUsesComposerPsr4PathsToFilterScopeByDefault(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-php-file-finder');
        mkdir($basePath . '/src');
        mkdir($basePath . '/tests');

        file_put_contents($basePath . '/composer.json', <<<'JSON'
            {
                "autoload": {"psr-4": {"App\\": "src/"}},
                "autoload-dev": {"psr-4": {"App\\Tests\\": "tests/"}}
            }
            JSON);
        file_put_contents($basePath . '/src/Foo.php', '<?php');
        file_put_contents($basePath . '/tests/FooTest.php', '<?php');
        file_put_contents($basePath . '/Outside.php', '<?php');

        $filtered = $this->filesFromScope(
            new PhpFileFinder(),
            $basePath,
            Architecture::define(),
            [
                $basePath . '/src/Foo.php',
                $basePath . '/tests/FooTest.php',
                $basePath . '/Outside.php',
            ],
        );

        $this->assertSame(
            [
                Path::normalise($basePath . '/src/Foo.php', canonicalise: true),
                Path::normalise($basePath . '/tests/FooTest.php', canonicalise: true),
            ],
            $filtered,
        );
    }

    public function testPrefersDefinedSourceLayerOverComposerPsr4PathsByDefault(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-php-file-finder');
        mkdir($basePath . '/src');
        mkdir($basePath . '/tests');

        file_put_contents($basePath . '/composer.json', <<<'JSON'
            {
                "autoload": {"psr-4": {"App\\": "src/"}},
                "autoload-dev": {"psr-4": {"App\\Tests\\": "tests/"}}
            }
            JSON);
        file_put_contents($basePath . '/src/Foo.php', '<?php');
        file_put_contents($basePath . '/tests/FooTest.php', '<?php');

        $scopeFiles    = [$basePath . '/src/Foo.php', $basePath . '/tests/FooTest.php'];
        $sourceFile    = Path::normalise($basePath . '/src/Foo.php', canonicalise: true);
        $architecture  = Architecture::define()->layer('Source', 'src');
        $phpFileFinder = new PhpFileFinder();

        $this->assertSame(
            [$sourceFile],
            $this->filesFromScope($phpFileFinder, $basePath, $architecture, $scopeFiles),
        );

        // An empty Source layer is synthesised from composer.json by the
        // Analyser, so the finder keeps the same PSR-4 fallback for it.
        $this->assertCount(
            2,
            $this->filesFromScope($phpFileFinder, $basePath, Architecture::define()->layer('Source', []), $scopeFiles),
        );
    }

    public function testEachFinderFiltersScopeUsingItsOwnSourcePaths(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-php-file-finder');
        mkdir($basePath . '/src');
        mkdir($basePath . '/custom');

        $sourceFile = $basePath . '/src/Foo.php';
        $customFile = $basePath . '/custom/Bar.php';
        file_put_contents($sourceFile, '<?php final class Foo {}');
        file_put_contents($customFile, '<?php final class Bar {}');

        $scopeFiles = [$sourceFile, $customFile];

        $this->assertSame(
            [Path::normalise($sourceFile, canonicalise: true)],
            $this->filesFromScope(new PhpFileFinder(['src/']), $basePath, Architecture::define(), $scopeFiles),
        );
        $this->assertSame(
            [Path::normalise($customFile, canonicalise: true)],
            $this->filesFromScope(new PhpFileFinder(['custom/']), $basePath, Architecture::define(), $scopeFiles),
        );
    }

    public function testSupportsSourcePathPointingToSinglePhpFile(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-php-file-finder');
        mkdir($basePath . '/src/Nested', 0777, true);

        foreach (
            [
                '/src/Foo.php',
                '/src/Bar.php',
                '/src/Skipped.php',
                '/src/notes.txt',
                '/src/Nested/Baz.php',
            ] as $file
        ) {
            file_put_contents($basePath . $file, '<?php');
        }

        $fooFile       = Path::normalise($basePath . '/src/Foo.php', canonicalise: true);
        $bazFile       = Path::normalise($basePath . '/src/Nested/Baz.php', canonicalise: true);
        $architecture  = Architecture::define()->layer('Source', [
            'src/Foo.php',
            'src/Skipped.php',
            'src/notes.txt',
            'src/Missing.php',
            'src/Nested',
            'src/Nested/Baz.php',
        ]);
        $skipPaths     = ['src/Skipped.php'];
        $phpFileFinder = new PhpFileFinder();

        $this->assertSame(
            [$fooFile, $bazFile],
            $this->filesFromScope(
                $phpFileFinder,
                $basePath,
                $architecture,
                [
                    $basePath . '/src/Foo.php',
                    $basePath . '/src/Bar.php',
                    $basePath . '/src/Skipped.php',
                    $basePath . '/src/notes.txt',
                    $basePath . '/src/Nested/Baz.php',
                ],
                $skipPaths,
            ),
        );
    }

    /**
     * @param list<string> $scopeFiles
     * @param list<string> $skipPaths
     * @return list<string>
     */
    private function filesFromScope(
        PhpFileFinder $phpFileFinder,
        string $basePath,
        Architecture $architecture,
        array $scopeFiles,
        array $skipPaths = [],
    ): array {
        $fileAnalyses = [];

        foreach ($scopeFiles as $scopeFile) {
            $scopeFile                = Path::normalise($scopeFile, canonicalise: true);
            $fileAnalyses[$scopeFile] = new FileAnalysis(
                file: $scopeFile,
                hasUtf8Bom: false,
                hasValidUtf8: true,
                invalidPhpTagLine: null,
                hasValidAst: true,
                declaresSymbols: false,
                hasSideEffects: false,
                sideEffectLine: 1,
            );
        }

        return array_keys(
            $phpFileFinder->fileAnalysesFromScope($basePath, $architecture, $fileAnalyses, $skipPaths),
        );
    }
}
