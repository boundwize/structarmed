<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\File;

use Boundwize\StructArmed\File\PhpFileCollector;
use Boundwize\StructArmed\File\SkipPathMatcher;
use Boundwize\StructArmed\Tests\Support\TemporaryDirectoryCleanupTrait;
use Boundwize\StructArmed\Util\Path;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RecursiveCallbackFilterIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use UnexpectedValueException;

use function chdir;
use function dirname;
use function escapeshellarg;
use function exec;
use function file_put_contents;
use function getcwd;
use function implode;
use function is_dir;
use function mkdir;
use function realpath;
use function sort;
use function sprintf;
use function str_replace;
use function symlink;

use const PHP_OS_FAMILY;

#[CoversClass(PhpFileCollector::class)]
final class PhpFileCollectorTest extends TestCase
{
    use TemporaryDirectoryCleanupTrait;

    /**
     * Every root alias and skip path form yields the same files, in the same order,
     * as canonicalising each discovered file with realpath().
     */
    public function testCollectsSameFilesAsCanonicalisingEveryFile(): void
    {
        // sys_get_temp_dir() is itself a symlink on macOS (/var -> /private/var)
        $basePath = $this->makeTemporaryDirectory('structarmed-collector');
        foreach (
            [
                'src/A.php',
                'src/notes.txt',
                'src/Sub/B.php',
                'src/Skipped/C.php',
                'src/Gen/Nested/D.php',
                'src-extra/E.php',
                'outside/F.php',
            ] as $file
        ) {
            $this->createFile($basePath . '/' . $file);
        }

        symlink($basePath . '/outside', $basePath . '/src/LinkedDirectory');
        symlink($basePath . '/outside/F.php', $basePath . '/src/Linked.php');

        $canonicalBasePath = realpath($basePath);
        $this->assertIsString($canonicalBasePath);

        $roots = [
            $basePath . '/src',
            $basePath . '/src/',
            $basePath . '/src-extra/../src',
            $basePath . '/./src',
            $canonicalBasePath . '/src',
        ];

        if (PHP_OS_FAMILY === 'Windows') {
            // isLink() is false for a junction, so the walk descends into it like a plain
            // directory; registered last, it is removed first, before its target
            $junction = $this->registerTemporaryPath($basePath . '/src-extra/Junction');
            exec(sprintf(
                'mklink /J %s %s',
                escapeshellarg(str_replace('/', '\\', $junction)),
                escapeshellarg(str_replace('/', '\\', $basePath . '/outside'))
            ));
            $this->assertDirectoryExists($junction);
            $roots[] = $basePath . '/src-extra';
        } else {
            symlink($basePath . '/src', $basePath . '/src-link');
            $roots[] = $basePath . '/src-link';
        }

        $skipPathSets = [
            [],
            ['src/Skipped'],
            ['src/Skipped/C.php'],
            [$canonicalBasePath . '/src/Skipped/'],
            ['src/*/Nested', '*.txt'],
            ['src'],
        ];

        $phpFileCollector = new PhpFileCollector();

        foreach ($roots as $root) {
            foreach ($skipPathSets as $skipPaths) {
                $collected = $phpFileCollector->collect($root, SkipPathMatcher::compile($basePath, $skipPaths));

                // A differently spelled base path compiles a separate matcher, so neither
                // side reads skip decisions the other memoised.
                $this->assertSame(
                    $this->collectCanonicalisingEveryFile($root, SkipPathMatcher::compile($basePath . '/', $skipPaths)),
                    $collected,
                    $root . ' skipping ' . implode(', ', $skipPaths)
                );
                $this->assertSame(
                    $collected,
                    $phpFileCollector->collect($root, SkipPathMatcher::compile($basePath, $skipPaths))
                );
            }
        }

        $collected = $phpFileCollector->collect(
            $basePath . '/src-extra/../src',
            SkipPathMatcher::compile($basePath, ['src/Skipped'])
        );
        sort($collected);

        $this->assertSame(
            [
                Path::normalise($canonicalBasePath . '/src/A.php'),
                Path::normalise($canonicalBasePath . '/src/Gen/Nested/D.php'),
                Path::normalise($canonicalBasePath . '/src/Sub/B.php'),
            ],
            $collected
        );
    }

    public function testCollectedFilesStayTheSameWhenCanonicalisedAgain(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-collector-repeat');

        $this->createFile($basePath . '/src/A.php');
        $this->createFile($basePath . '/src/Sub/B.php');
        $this->createFile($basePath . '/src/Skipped/C.php');

        $canonicalBasePath = realpath($basePath);
        $this->assertIsString($canonicalBasePath);

        $skipPathMatcher  = SkipPathMatcher::compile($basePath, ['src/Skipped']);
        $phpFileCollector = new PhpFileCollector();
        $collected        = $phpFileCollector->collect($basePath . '/src', $skipPathMatcher);

        $workingDirectory = getcwd();
        $this->assertIsString($workingDirectory);
        chdir($basePath);

        try {
            $collectedFromRelativeRoot = $phpFileCollector->collect('src', $skipPathMatcher);
        } finally {
            chdir($workingDirectory);
        }

        $this->assertSame($collected, $collectedFromRelativeRoot);

        foreach ($collected as $file) {
            $this->assertSame(Path::normalise((string) realpath($file)), $file);
            $this->assertSame($file, Path::normalise($file, canonicalise: true));
            $this->assertFalse($skipPathMatcher->isSkipped($file));
        }

        sort($collected);

        $this->assertSame(
            [
                Path::normalise($canonicalBasePath . '/src/A.php'),
                Path::normalise($canonicalBasePath . '/src/Sub/B.php'),
            ],
            $collected
        );
        $this->assertTrue($skipPathMatcher->isSkipped($basePath . '/src/Skipped/C.php'));
    }

    public function testOnlyConfiguredRootsAreVisitedOnceBeforeFileDeduplication(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-collector-roots');
        $this->createFile($basePath . '/src/Sub/Nested/A.php');
        $this->createFile($basePath . '/src/B.php');
        mkdir($basePath . '/src/Empty');

        $parent    = Path::normalise($basePath . '/src', canonicalise: true);
        $child     = $parent . '/Sub';
        $empty     = $parent . '/Empty';
        $collector = new PhpFileCollector();
        $matcher   = SkipPathMatcher::compile($basePath, []);
        $all       = $collector->collect($parent, $matcher);
        $nested    = [$child . '/Nested/A.php'];

        $roots = [$parent => false, $child => false, $empty => false];
        $this->assertSame($all, $collector->collect($parent, $matcher, $roots));
        if (PHP_OS_FAMILY === 'Windows') {
            // Junctions prevent assuming that a walk stays canonical.
            $this->assertSame([$parent => false, $child => false, $empty => false], $roots);
            $this->assertSame($nested, $collector->collect($child, $matcher, $roots));

            return;
        }

        $this->assertSame([$parent => true, $child => true, $empty => true], $roots);
        $this->assertSame([], $collector->collect($child, $matcher, $roots));

        $roots = [$parent => false, $child => false];
        $this->assertSame($nested, $collector->collect($child, $matcher, $roots));
        $this->assertSame([$parent . '/B.php'], $collector->collect($parent, $matcher, $roots));
    }

    public function testThrowsWhenDirectoryCannotBeRead(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-collector-unreadable');

        $this->expectException(UnexpectedValueException::class);
        $this->expectExceptionMessage('Failed to read directory [' . $basePath . '/missing].');

        (new PhpFileCollector())->collect($basePath . '/missing', SkipPathMatcher::compile($basePath, []));
    }

    public function testCollectsEmptyFiles(): void
    {
        $basePath = $this->makeTemporaryDirectory('structarmed-collector-empty');

        $this->createFile($basePath . '/src/A.php');
        $this->createFile($basePath . '/src/Empty.php', '');
        $this->createFile($basePath . '/src/OnlyEmpty/Empty.php', '');

        $canonicalBasePath = realpath($basePath);
        $this->assertIsString($canonicalBasePath);

        $collected = (new PhpFileCollector())->collect($basePath . '/src', SkipPathMatcher::compile($basePath, []));
        sort($collected);

        $this->assertSame(
            [
                Path::normalise($canonicalBasePath . '/src/A.php'),
                Path::normalise($canonicalBasePath . '/src/Empty.php'),
                Path::normalise($canonicalBasePath . '/src/OnlyEmpty/Empty.php'),
            ],
            $collected
        );
    }

    /**
     * The collector as it was before skipping per-file realpath().
     *
     * @return list<string>
     */
    private function collectCanonicalisingEveryFile(string $directory, SkipPathMatcher $skipPathMatcher): array
    {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveCallbackFilterIterator(
                new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
                static fn (SplFileInfo $file): bool => ! $file->isLink()
                    && ($file->isDir() || $file->getExtension() === 'php')
                    && ! $skipPathMatcher->isSkipped($file->getPathname())
            ),
            RecursiveIteratorIterator::LEAVES_ONLY
        );

        $files = [];

        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            $files[] = Path::normalise($file->getPathname(), canonicalise: true);
        }

        return $files;
    }

    private function createFile(string $path, string $contents = '<?php'): void
    {
        if (! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }

        file_put_contents($path, $contents);
    }
}
