<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Tests\Analyser;

use Boundwize\StructArmed\Analyser\FileAnalysis;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

use function serialize;
use function unserialize;

#[CoversClass(FileAnalysis::class)]
final class FileAnalysisTest extends TestCase
{
    /**
     * The worker payload carries one file analysis per file, so it must survive
     * serialize() and come back with every numeric literal tuple as it was.
     *
     * @param list<array{int, string, int|float}> $largeNumericLiterals
     */
    #[DataProvider('largeNumericLiterals')]
    public function testSurvivesSerializeRoundTrip(array $largeNumericLiterals): void
    {
        $fileAnalysis = new FileAnalysis(
            file: '/src/Foo.php',
            hasUtf8Bom: false,
            hasValidUtf8: true,
            invalidPhpTagLine: null,
            hasValidAst: true,
            declaresSymbols: true,
            hasSideEffects: true,
            sideEffectLine: 9,
            nonCanonicalKeywordConstants: [[9, 'TRUE']],
            largeNumericLiterals: $largeNumericLiterals,
            attributesWithEmptyParentheses: [[13, 'Acme\Marker']],
        );

        $copy = unserialize(serialize($fileAnalysis));

        $this->assertInstanceOf(FileAnalysis::class, $copy);
        $this->assertEquals($fileAnalysis, $copy);
        $this->assertSame($largeNumericLiterals, $copy->largeNumericLiterals);
    }

    /** @return iterable<string, array{list<array{int, string, int|float}>}> */
    public static function largeNumericLiterals(): iterable
    {
        yield 'none' => [[]];
        yield 'one' => [[[11, '1000000', 1_000_000]]];
        yield 'integers and floats' => [[[11, '1_000', 1000], [11, '0x1F40', 8000], [14, '1500.50', 1500.5]]];
    }

    public function testSerializesLargeNumericLiteralsAsOneListPerTuplePosition(): void
    {
        $fileAnalysis = new FileAnalysis(
            file: '/src/Foo.php',
            hasUtf8Bom: false,
            hasValidUtf8: true,
            invalidPhpTagLine: null,
            hasValidAst: true,
            declaresSymbols: true,
            hasSideEffects: false,
            sideEffectLine: 1,
            largeNumericLiterals: [[11, '1_000', 1000], [14, '1500.50', 1500.5]],
        );

        $this->assertSame(
            [[11, 14], ['1_000', '1500.50'], [1000, 1500.5]],
            $fileAnalysis->__serialize()['largeNumericLiterals'],
        );
    }

    public function testSerializesNoLargeNumericLiteralsAsAnEmptyList(): void
    {
        $fileAnalysis = new FileAnalysis(
            file: '/src/Foo.php',
            hasUtf8Bom: false,
            hasValidUtf8: true,
            invalidPhpTagLine: null,
            hasValidAst: true,
            declaresSymbols: true,
            hasSideEffects: false,
            sideEffectLine: 1,
        );

        $this->assertSame([], $fileAnalysis->__serialize()['largeNumericLiterals']);
    }
}
