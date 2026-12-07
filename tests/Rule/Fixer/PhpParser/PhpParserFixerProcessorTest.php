<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Rule\Fixer\PhpParser;

use Boundwize\StructArmed\Rule\Fixer\PhpParser\EnumCase\MoveEnumCaseToOwnLineVisitor;
use Boundwize\StructArmed\Rule\Fixer\PhpParser\Function_\RemoveFunctionVisitor;
use Boundwize\StructArmed\Rule\Fixer\PhpParser\FunctionLike\AddStaticAnonymousFunctionVisitor;
use Boundwize\StructArmed\Rule\Fixer\PhpParser\PhpParserFixerProcessor;
use Boundwize\StructArmed\Util\Path;
use PhpParser\Node;
use PhpParser\Node\Stmt\Function_;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

use function array_map;
use function file_get_contents;
use function file_put_contents;
use function mkdir;
use function rmdir;
use function sys_get_temp_dir;
use function tempnam;
use function uniqid;
use function unlink;

#[CoversClass(PhpParserFixerProcessor::class)]
final class PhpParserFixerProcessorTest extends TestCase
{
    private const CODE = <<<'PHP'
<?php

namespace App;

enum Status { case Active; case Inactive; }

function unused(): void
{
}

function callback(): \Closure { return fn () => 42; }

PHP;

    public function testProcessReportsNoLineCountChangeWhenFixKeepsTheLines(): void
    {
        $file                                             = $this->temporaryPhpFile(self::CODE);
        PhpParserFixerProcessor::$lastFixChangedLineCount = true;

        try {
            $this->assertTrue((new PhpParserFixerProcessor())->process(
                $file,
                new AddStaticAnonymousFunctionVisitor(11),
            ));
            $this->assertFalse(PhpParserFixerProcessor::$lastFixChangedLineCount);
            $this->assertStringContainsString('return static fn () => 42;', (string) file_get_contents($file));
        } finally {
            unlink($file);
        }
    }

    public function testProcessReportsLineCountChangeWhenFixAddsOrRemovesLines(): void
    {
        $file                    = $this->temporaryPhpFile(self::CODE);
        $phpParserFixerProcessor = new PhpParserFixerProcessor();

        try {
            PhpParserFixerProcessor::$lastFixChangedLineCount = false;

            $this->assertTrue($phpParserFixerProcessor->process(
                $file,
                new MoveEnumCaseToOwnLineVisitor('App\Status', 'Inactive'),
            ));
            $this->assertTrue(PhpParserFixerProcessor::$lastFixChangedLineCount);
            PhpParserFixerProcessor::$lastFixChangedLineCount = false;

            $this->assertTrue($phpParserFixerProcessor->process(
                $file,
                $this->removeFunctionVisitor('unused'),
            ));
            $this->assertTrue(PhpParserFixerProcessor::$lastFixChangedLineCount);
            $this->assertStringNotContainsString('unused', (string) file_get_contents($file));
        } finally {
            unlink($file);
        }
    }

    public function testProcessAppliesEveryVisitorInOneTraversalAndRefusesSkippingReturns(): void
    {
        $file                    = $this->temporaryPhpFile(self::CODE);
        $phpParserFixerProcessor = new PhpParserFixerProcessor();

        try {
            $this->assertTrue($phpParserFixerProcessor->process(
                $file,
                [$this->removeFunctionVisitor('unused'), new AddStaticAnonymousFunctionVisitor(11)],
            ));

            $fixedCode = (string) file_get_contents($file);
            $this->assertStringNotContainsString('unused', $fixedCode);
            $this->assertStringContainsString('return static fn () => 42;', $fixedCode);

            $skippingVisitor = new class extends NodeVisitorAbstract {
                public function enterNode(Node $node): int
                {
                    return NodeVisitor::DONT_TRAVERSE_CHILDREN;
                }
            };

            // On its own a visitor hides nodes from no other visitor.
            $this->assertFalse($phpParserFixerProcessor->process($file, $skippingVisitor));

            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('may not return NodeVisitor::DONT_TRAVERSE_CHILDREN');

            $phpParserFixerProcessor->process($file, [$skippingVisitor, new AddStaticAnonymousFunctionVisitor(11)]);
        } finally {
            unlink($file);
        }
    }

    /** @return iterable<string, array{non-empty-list<string>}> */
    public static function provideGuardedFunctionRemovalOrders(): iterable
    {
        yield 'guarded function first' => [['App\\guarded', 'App\\sibling']];
        yield 'guarded function last' => [['App\\sibling', 'App\\guarded']];
    }

    /** @param non-empty-list<string> $functionNames */
    #[DataProvider('provideGuardedFunctionRemovalOrders')]
    public function testProcessRemovesSharedFunctionExistsGuardInAnyVisitorOrder(array $functionNames): void
    {
        $file = $this->temporaryPhpFile(<<<'PHP'
<?php

namespace App;

if (! function_exists('App\guarded')) {
    function guarded(): void
    {
    }

    function sibling(): void
    {
    }
}

function keep(): void
{
}

PHP);

        try {
            // The guard is emptied by two visitors together; only the one that
            // removed the guarded function knows it may go.
            $this->assertTrue((new PhpParserFixerProcessor())->process($file, array_map(
                static fn (string $functionName): RemoveFunctionVisitor => new RemoveFunctionVisitor($functionName),
                $functionNames,
            )));

            $this->assertSame(<<<'PHP'
<?php

namespace App;

function keep(): void
{
}

PHP, (string) file_get_contents($file));
        } finally {
            unlink($file);
        }
    }

    public function testProcessDoesNotLeakLineCountChangeIntoLaterCalls(): void
    {
        $file                                             = $this->temporaryPhpFile(self::CODE);
        $otherFile                                        = $this->temporaryPhpFile(self::CODE);
        $phpParserFixerProcessor                          = new PhpParserFixerProcessor();
        PhpParserFixerProcessor::$lastFixChangedLineCount = false;

        try {
            $this->assertTrue($phpParserFixerProcessor->process(
                $file,
                $this->removeFunctionVisitor('unused'),
            ));
            $this->assertTrue(PhpParserFixerProcessor::$lastFixChangedLineCount);

            // The flag is shared by the next calls: a fix of another
            // file that keeps its lines, then fixes that change nothing.
            $this->assertTrue($phpParserFixerProcessor->process(
                $otherFile,
                new AddStaticAnonymousFunctionVisitor(11),
            ));
            $this->assertFalse(PhpParserFixerProcessor::$lastFixChangedLineCount);
            PhpParserFixerProcessor::$lastFixChangedLineCount = true;

            $this->assertFalse($phpParserFixerProcessor->process(
                $file,
                $this->removeFunctionVisitor('unused'),
            ));
            $this->assertFalse(PhpParserFixerProcessor::$lastFixChangedLineCount);
            PhpParserFixerProcessor::$lastFixChangedLineCount = true;

            $this->assertFalse($phpParserFixerProcessor->process(
                $file . '-missing',
                $this->removeFunctionVisitor('unused'),
            ));
            $this->assertFalse(PhpParserFixerProcessor::$lastFixChangedLineCount);
        } finally {
            unlink($file);
            unlink($otherFile);
        }
    }

    public function testProcessReportsLineCountChangeWhenFixDeletesTheFile(): void
    {
        $file                                             = $this->temporaryPhpFile(<<<'PHP'
<?php

namespace App;

function unused(): void
{
}

PHP);
        PhpParserFixerProcessor::$lastFixChangedLineCount = false;

        $this->assertTrue((new PhpParserFixerProcessor())->process(
            $file,
            $this->removeFunctionVisitor('unused'),
            true,
        ));
        $this->assertTrue(PhpParserFixerProcessor::$lastFixChangedLineCount);
        $this->assertFileDoesNotExist($file);
    }

    public function testProcessRemovesDeletedFileFromComposerAutoload(): void
    {
        $directory = sys_get_temp_dir() . '/structarmed-php-fixer-' . uniqid();
        mkdir($directory . '/src', recursive: true);

        $composerFile = $directory . '/composer.json';
        $file         = $directory . '/src/functions.php';

        file_put_contents($composerFile, <<<'JSON'
{
    "name": "acme/app",
    "autoload": {
        "psr-4": { "App\\": "src/" },
        "classmap": ["src/functions.php", "lib/"],
        "files": [
            "./src/functions.php"
        ]
    }
}

JSON);
        file_put_contents($file, <<<'PHP'
<?php

namespace App;

function unused(): void
{
}

PHP);

        PhpParserFixerProcessor::$autoloadChangedComposerFiles = [];

        try {
            $this->assertTrue((new PhpParserFixerProcessor())->process(
                $file,
                $this->removeFunctionVisitor('unused'),
                true,
            ));
            $this->assertTrue(PhpParserFixerProcessor::$lastFixChangedLineCount);
            $this->assertFileDoesNotExist($file);
            $this->assertSame(
                [
                    Path::normalise($composerFile, canonicalise: true) => [
                        'src/functions.php' => ['autoload classmap', 'autoload files'],
                    ],
                ],
                PhpParserFixerProcessor::$autoloadChangedComposerFiles
            );
            $this->assertSame(<<<'JSON'
{
    "name": "acme/app",
    "autoload": {
        "psr-4": { "App\\": "src/" },
        "classmap": ["lib/"]
    }
}

JSON, file_get_contents($composerFile));
        } finally {
            unlink($composerFile);
            rmdir($directory . '/src');
            rmdir($directory);
        }
    }

    public function testProcessRemovesDeletedFileFromProjectComposerAutoloadAboveNestedComposerJson(): void
    {
        $directory = sys_get_temp_dir() . '/structarmed-php-fixer-' . uniqid();
        mkdir($directory . '/modules/Blog/src', recursive: true);

        $projectComposerFile = $directory . '/composer.json';
        $modulesComposerFile = $directory . '/modules/composer.json';
        $nestedComposerFile  = $directory . '/modules/Blog/composer.json';
        $file                = $directory . '/modules/Blog/src/helpers.php';

        file_put_contents($projectComposerFile, <<<'JSON'
{
    "autoload": {
        "files": ["modules/Blog/src/helpers.php"]
    }
}

JSON);
        // Neither the nearest nor the project one: left alone.
        file_put_contents($modulesComposerFile, <<<'JSON'
{
    "autoload": {
        "files": ["Blog/src/helpers.php"]
    }
}

JSON);
        file_put_contents($nestedComposerFile, <<<'JSON'
{
    "autoload": {
        "psr-4": { "Blog\\": "src/" },
        "files": ["src/helpers.php"]
    }
}

JSON);
        file_put_contents($file, <<<'PHP'
<?php

namespace Blog;

function unused(): void
{
}

PHP);

        PhpParserFixerProcessor::$autoloadChangedComposerFiles = [];
        PhpParserFixerProcessor::$projectBasePath              = $directory;

        try {
            $this->assertTrue((new PhpParserFixerProcessor())->process(
                $file,
                $this->removeFunctionVisitor('unused'),
                true,
            ));
            $this->assertFileDoesNotExist($file);
            $this->assertSame(
                [
                    Path::normalise($nestedComposerFile, canonicalise: true),
                    Path::normalise($projectComposerFile, canonicalise: true),
                ],
                PhpParserFixerProcessor::$lastFixChangedComposerFiles
            );
            $this->assertSame(
                [
                    Path::normalise($nestedComposerFile, canonicalise: true)  => [
                        'src/helpers.php' => ['autoload files'],
                    ],
                    Path::normalise($projectComposerFile, canonicalise: true) => [
                        'modules/Blog/src/helpers.php' => ['autoload files'],
                    ],
                ],
                PhpParserFixerProcessor::$autoloadChangedComposerFiles
            );
            $this->assertSame("{\n}\n", file_get_contents($projectComposerFile));
            $this->assertStringContainsString('Blog/src/helpers.php', (string) file_get_contents($modulesComposerFile));
            $this->assertStringNotContainsString('helpers.php', (string) file_get_contents($nestedComposerFile));

            // A file outside the project root leaves the project composer.json alone.
            PhpParserFixerProcessor::$projectBasePath = $directory . '/modules/Blog/src';
            file_put_contents($file, "<?php\n\nfunction unused(): void\n{\n}\n");
            file_put_contents($nestedComposerFile, '{"autoload": {"files": ["src/helpers.php", "src/other.php"]}}');

            $this->assertTrue((new PhpParserFixerProcessor())->process(
                $file,
                $this->removeFunctionVisitor('unused'),
                true,
            ));
            $this->assertSame(
                [Path::normalise($nestedComposerFile, canonicalise: true)],
                PhpParserFixerProcessor::$lastFixChangedComposerFiles
            );
        } finally {
            PhpParserFixerProcessor::$projectBasePath              = null;
            PhpParserFixerProcessor::$autoloadChangedComposerFiles = [];

            unlink($projectComposerFile);
            unlink($modulesComposerFile);
            unlink($nestedComposerFile);
            rmdir($directory . '/modules/Blog/src');
            rmdir($directory . '/modules/Blog');
            rmdir($directory . '/modules');
            rmdir($directory);
        }
    }

    public function testProcessOnlyRewritesComposerJsonThatCanListTheDeletedFile(): void
    {
        $directory = sys_get_temp_dir() . '/structarmed-php-fixer-' . uniqid();
        mkdir($directory . '/src', recursive: true);

        $composerFile = $directory . '/composer.json';
        $file         = $directory . '/src/functions.php';

        // Composer JSON => expected result, null when it must be left untouched.
        $cases = [
            // Not listed: nothing to parse, nothing rewritten.
            <<<'JSON'
{
    "autoload": {
        "psr-4": { "App\\": "src/" },
        "files": ["src/helpers.php", "lib/Functions.php"]
    }
}

JSON => null,
            // Same file name elsewhere: parsed, still left alone.
            <<<'JSON'
{
    "autoload-dev": {
        "files": ["lib/functions.php"]
    }
}

JSON => null,
            // Escaped key, slash and file name.
            <<<'JSON'
{
    "autoload-dev": {
        "classmap": ["src\/functions.php", "lib/"]
    }
}

JSON => <<<'JSON'
{
    "autoload-dev": {
        "classmap": ["lib/"]
    }
}

JSON,
            // Duplicate key, Windows separators.
            <<<'JSON'
{
    "autoload": {
        "files": [".\\src\\functions.php", "src/other.php"]
    },
    "autoload": {
        "files": ["src/other.php"]
    }
}

JSON => <<<'JSON'
{
    "autoload": {
        "files": ["src/other.php"]
    },
    "autoload": {
        "files": ["src/other.php"]
    }
}

JSON,
        ];

        try {
            foreach ($cases as $json => $expectedJson) {
                file_put_contents($composerFile, $json);
                file_put_contents($file, "<?php\n\nfunction unused(): void\n{\n}\n");

                $this->assertTrue((new PhpParserFixerProcessor())->process(
                    $file,
                    $this->removeFunctionVisitor('unused'),
                    true,
                ));
                $this->assertFileDoesNotExist($file);
                $this->assertSame($expectedJson ?? $json, file_get_contents($composerFile));
                $this->assertSame(
                    $expectedJson === null ? [] : [Path::normalise($composerFile, canonicalise: true)],
                    PhpParserFixerProcessor::$lastFixChangedComposerFiles
                );
            }
        } finally {
            PhpParserFixerProcessor::$autoloadChangedComposerFiles = [];

            unlink($composerFile);
            rmdir($directory . '/src');
            rmdir($directory);
        }
    }

    private function removeFunctionVisitor(string $functionName): NodeVisitor
    {
        return new class ($functionName) extends NodeVisitorAbstract {
            public function __construct(private readonly string $functionName)
            {
            }

            public function leaveNode(Node $node): ?int
            {
                return $node instanceof Function_ && $node->name->toString() === $this->functionName
                    ? NodeVisitor::REMOVE_NODE
                    : null;
            }
        };
    }

    private function temporaryPhpFile(string $contents): string
    {
        $file = tempnam(sys_get_temp_dir(), 'structarmed-php-fixer-');
        $this->assertIsString($file);

        file_put_contents($file, $contents);

        return $file;
    }
}
