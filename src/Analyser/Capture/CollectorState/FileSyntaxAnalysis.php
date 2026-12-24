<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\Capture\CollectorState;

use PhpParser\Token;

/**
 * Source context and spelling facts for one file. The facts are retained after
 * traversal so the extractor can read them, then replaced when starting the
 * next file; the token reference is released as soon as traversal completes.
 *
 * @internal
 */
final class FileSyntaxAnalysis
{
    /**
     * Keyword constants not spelled in canonical lowercase, as [line, spelling
     * as written]; a leading backslash marks a fully qualified form.
     *
     * @var list<array{int, string}>
     */
    public array $nonCanonicalKeywordConstants = [];

    /**
     * Numeric literals of at least 1000 as [line, spelling, evaluated value].
     *
     * @var list<array{int, string, int|float}>
     */
    public array $largeNumericLiterals = [];

    /** @var list<array{int, string}> Empty attribute parentheses as [line, resolved attribute name] */
    public array $attributesWithEmptyParentheses = [];

    /** @param array<Token> $tokens The source tokens for facts not carried by the AST */
    public function __construct(
        public readonly string $file,
        public array $tokens,
    ) {
    }
}
