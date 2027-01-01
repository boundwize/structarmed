<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\File;

use Boundwize\StructArmed\File\SkipPathMatcher;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use WeakReference;

use function chdir;
use function getcwd;
use function mkdir;
use function realpath;
use function rmdir;
use function sys_get_temp_dir;
use function uniqid;

#[CoversClass(SkipPathMatcher::class)]
final class SkipPathMatcherTest extends TestCase
{
    public function testCacheDoesNotRetainUnusedMatchersOrTheirKeys(): void
    {
        $instances = new ReflectionProperty(SkipPathMatcher::class, 'instances');
        $before    = $instances->getValue();

        for ($index = 0; $index < 10; ++$index) {
            $matcher = SkipPathMatcher::compile('/unused-project-' . $index, ['vendor/']);
            $this->assertFalse($matcher->isSkipped('/unused-project-' . $index . '/src/Foo.php', true));
            $reference = WeakReference::create($matcher);

            unset($matcher);

            $this->assertNull($reference->get());
        }

        $this->assertSame($before, $instances->getValue());
    }

    public function testOnlyRuleChecksRetainSkipDecisions(): void
    {
        $matcher = SkipPathMatcher::compile('/project', ['vendor/']);
        $results = new ReflectionProperty(SkipPathMatcher::class, 'results');

        $this->assertTrue($matcher->isSkipped('/project/vendor', isCanonical: true));
        $this->assertFalse($matcher->isSkipped('/project/src/Foo.php', isCanonical: true));
        $this->assertSame([], $results->getValue($matcher));

        $this->assertFalse($matcher->isSkipped('/project/src/Foo.php'));
        $this->assertSame(['/project/src/Foo.php' => false], $results->getValue($matcher));
    }

    public function testReleasingClonePreservesSharedInstance(): void
    {
        $matcher = SkipPathMatcher::compile('/cloned-project', ['vendor/']);
        $clone   = clone $matcher;

        unset($clone);

        $this->assertSame($matcher, SkipPathMatcher::compile('/cloned-project', ['vendor/']));
    }

    public function testCompileReturnsSameInstanceForSameBasePathAndSkipPaths(): void
    {
        $this->assertSame(
            SkipPathMatcher::compile('/project', ['src/', 'vendor/']),
            SkipPathMatcher::compile('/project', ['src/', 'vendor/'])
        );
    }

    public function testCompileReturnsSameInstanceRegardlessOfSkipPathOrder(): void
    {
        $this->assertSame(
            SkipPathMatcher::compile('/project', ['src/', 'vendor/']),
            SkipPathMatcher::compile('/project', ['vendor/', 'src/'])
        );
    }

    public function testCompileReturnsSameInstanceRegardlessOfDuplicateSkipPaths(): void
    {
        $this->assertSame(
            SkipPathMatcher::compile('/project', ['src/', 'vendor/']),
            SkipPathMatcher::compile('/project', ['vendor/', 'src/', 'vendor/'])
        );
    }

    public function testCompileReturnsDifferentInstanceForDifferentSkipPaths(): void
    {
        $this->assertNotSame(
            SkipPathMatcher::compile('/project', ['src/']),
            SkipPathMatcher::compile('/project', ['vendor/'])
        );
    }

    public function testCompileReturnsDifferentInstanceWhenSkipPathsJoinToTheSameText(): void
    {
        // Two paths against one path that reads like both, length and all.
        $this->assertNotSame(
            SkipPathMatcher::compile('/project', ['a', 'b']),
            SkipPathMatcher::compile('/project', ['a1:b'])
        );
        $this->assertNotSame(
            SkipPathMatcher::compile('/project', ['a', 'b']),
            SkipPathMatcher::compile('/project', ['a,b'])
        );
    }

    public function testCompileReturnsDifferentInstanceForDifferentBasePath(): void
    {
        $this->assertNotSame(
            SkipPathMatcher::compile('/project-a', ['src/']),
            SkipPathMatcher::compile('/project-b', ['src/'])
        );
    }

    public function testDirectoryGlobSkipsDescendantsWithoutMatchingSiblingPrefixes(): void
    {
        foreach (['tests/**/Core', '/project/tests/**/Core'] as $pattern) {
            $matcher = SkipPathMatcher::compile('/project', [$pattern]);

            $this->assertTrue($matcher->isSkipped('/project/tests/functional/Core'));
            $this->assertTrue($matcher->isSkipped('/project/tests/functional/Core/Foo.php'));
            $this->assertTrue($matcher->isSkipped('/project/tests/functional/Core/Nested/Foo.php'));
            $this->assertFalse($matcher->isSkipped('/project/tests/functional/CoreExtra/Foo.php'));
            $this->assertFalse($matcher->isSkipped('/other/tests/functional/Core/Foo.php'));
        }
    }

    public function testTrailingWildcardGlobSkipsDescendants(): void
    {
        $skipPathMatcher = SkipPathMatcher::compile('/project', ['*tests*', 'build*']);

        $this->assertTrue($skipPathMatcher->isSkipped('/project/tests/Foo.php'));
        $this->assertTrue($skipPathMatcher->isSkipped('/project/src/unittests/Nested/Foo.php'));
        $this->assertTrue($skipPathMatcher->isSkipped('/project/build-cache/Nested/Foo.php'));
        $this->assertFalse($skipPathMatcher->isSkipped('/project/src/Foo.php'));
    }

    public function testLeadingSlashSkipPathMatchesOnlyTheAbsoluteLocation(): void
    {
        $skipPathMatcher = SkipPathMatcher::compile('/project', ['/vendor']);

        $this->assertTrue($skipPathMatcher->isSkipped('/vendor/autoload.php'));
        $this->assertFalse($skipPathMatcher->isSkipped('/project/vendor/autoload.php'));
        $this->assertFalse($skipPathMatcher->isSkipped('/project/lib/Bar.php'));
    }

    public function testReorderedSkipPathsMatchIdentically(): void
    {
        $skipPathMatcher = SkipPathMatcher::compile('/project', ['vendor/', 'src/', 'src/']);

        $this->assertTrue($skipPathMatcher->isSkipped('/project/src/Foo.php'));
        $this->assertTrue($skipPathMatcher->isSkipped('/project/vendor/autoload.php'));
        $this->assertFalse($skipPathMatcher->isSkipped('/project/lib/Bar.php'));
    }

    public function testCanonicalPathMatchesLikeCanonicalisedPath(): void
    {
        $cases = [
            '/project'                   => [
                '/project/src/Foo.php',
                '/project/src',
                '/project/src-extra/Foo.php',
                '/project/tests/functional/Core/Foo.php',
                '/project/lib/Bar.php',
                '/vendor/autoload.php',
            ],
            'C:\\project'                => [
                'C:\\project\\src\\Foo.php',
                'C:\\project\\src-extra\\Foo.php',
                'C:\\project\\tests\\functional\\Core\\Foo.php',
                'C:\\project\\lib\\Bar.php',
            ],
            '\\\\server\\share\\project' => [
                '\\\\server\\share\\project\\src\\Foo.php',
                '\\\\server\\share\\project\\src-extra\\Foo.php',
                '\\\\server\\share\\project\\tests\\functional\\Core\\Foo.php',
                '\\\\server\\share\\project\\lib\\Bar.php',
            ],
        ];

        foreach ($cases as $basePath => $paths) {
            $skipPaths = ['src/', 'tests/**/Core', '/vendor'];
            // a trailing slash compiles a separate instance, so neither side reads the other's memoised decision
            $canonicalMatcher      = SkipPathMatcher::compile($basePath, $skipPaths);
            $canonicalisingMatcher = SkipPathMatcher::compile($basePath . '/', $skipPaths);
            $this->assertNotSame($canonicalMatcher, $canonicalisingMatcher);

            foreach ($paths as $path) {
                $this->assertSame(
                    $canonicalisingMatcher->isSkipped($path),
                    $canonicalMatcher->isSkipped($path, isCanonical: true),
                    $path
                );
            }
        }

        $skipPathMatcher = SkipPathMatcher::compile('C:\\project', ['src/']);
        $this->assertTrue($skipPathMatcher->isSkipped('C:\\project\\src\\Foo.php', isCanonical: true));
        $this->assertFalse($skipPathMatcher->isSkipped('C:\\project\\src-extra\\Foo.php', isCanonical: true));
        $this->assertFalse(SkipPathMatcher::compile('/project', [])->isSkipped('/project/src', isCanonical: true));
    }

    /**
     * A relative, non-glob skip path also matches its location resolved from the
     * current working directory, even when that differs from the base path.
     */
    public function testRelativeSkipPathMatchesLocationResolvedFromCurrentWorkingDirectory(): void
    {
        $workingDirectory = sys_get_temp_dir() . '/structarmed-skip-' . uniqid();
        mkdir($workingDirectory . '/skipme', 0777, true);

        $originalWorkingDirectory = getcwd();
        $this->assertNotFalse($originalWorkingDirectory);
        chdir($workingDirectory);

        try {
            $canonicalWorkingDirectory = realpath($workingDirectory);
            $this->assertNotFalse($canonicalWorkingDirectory);

            $skipPathMatcher = SkipPathMatcher::compile('/project', ['skipme']);

            // resolved from the current working directory
            $this->assertTrue($skipPathMatcher->isSkipped($canonicalWorkingDirectory . '/skipme/Foo.php'));
            // resolved against the base path
            $this->assertTrue($skipPathMatcher->isSkipped('/project/skipme/Foo.php'));
            $this->assertFalse($skipPathMatcher->isSkipped($canonicalWorkingDirectory . '/other/Foo.php'));
            $this->assertFalse($skipPathMatcher->isSkipped('/project/other/Foo.php'));
        } finally {
            chdir($originalWorkingDirectory);
            rmdir($workingDirectory . '/skipme');
            rmdir($workingDirectory);
        }
    }
}
