<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\Capture;

use Boundwize\StructArmed\Analyser\Extract\AnalysisNodeExtractor;
use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Util\InlineHtmlOpeningTagMatcher;
use Boundwize\StructArmed\Util\Path;
use Boundwize\StructArmed\Util\PhpParser\UnconditionallyDeclaredFunctions;
use Boundwize\StructArmed\Util\Utf8Encoding;
use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp;
use PhpParser\Node\Expr\AssignRef;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\Exit_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\PostDec;
use PhpParser\Node\Expr\PostInc;
use PhpParser\Node\Expr\PreDec;
use PhpParser\Node\Expr\PreInc;
use PhpParser\Node\Expr\Print_;
use PhpParser\Node\Expr\ShellExec;
use PhpParser\Node\Expr\Throw_;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\Const_;
use PhpParser\Node\Stmt\Declare_;
use PhpParser\Node\Stmt\Else_;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\InlineHTML;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Nop;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use PhpParser\Token;

use function array_key_exists;
use function file_get_contents;
use function is_array;
use function min;
use function preg_match;
use function str_contains;
use function str_starts_with;
use function substr;
use function substr_count;
use function trim;

use const T_HALT_COMPILER;
use const T_INLINE_HTML;
use const T_OPEN_TAG;

/**
 * @internal
 */
final class FileAnalysisProvider
{
    private ?Parser $parser = null;

    /** @var array<string, array<Node>|null> Typed as {@see NodeTraverser::traverse()} returns them. */
    private array $asts = [];

    /** @var array<string, bool> */
    private array $validAsts = [];

    /** @var array<string, true> Files whose cached AST has already passed through NameResolver. */
    private array $resolvedAsts = [];

    /** @var array<string, true> Lower-cased namespaced names of the functions the file being analysed declares. */
    private array $localFunctions = [];

    /** @var array<string, string> */
    private array $contents = [];

    /** @var array<string, int|null> Computed eagerly at parse time so token arrays are not retained by the provider. */
    private array $invalidPhpTagLines = [];

    /**
     * Creates a provider for analyses collected from an explicit analyser scope.
     *
     * @param array<string, FileAnalysis> $analyses
     * @param list<string> $scopeFiles
     */
    public static function forScope(array $analyses, array $scopeFiles): self
    {
        return new self($analyses, $scopeFiles);
    }

    /**
     * Analyses files outside the analyser: the facts only the analysis-node traversal
     * records come from the same extraction the analyser runs.
     *
     * @param list<string> $files
     * @return array<string, FileAnalysis> Keyed by the file as given.
     */
    public static function analyseFiles(array $files): array
    {
        return (new AnalysisNodeExtractor())->extract($files)->fileAnalyses;
    }

    /**
     * @param array<string, FileAnalysis> $analyses
     * @param list<string>|null $scopeFiles
     */
    public function __construct(
        private array $analyses = [],
        ?array $scopeFiles = null,
    ) {
        $this->analyses = $this->normaliseAnalyses($this->analyses);

        if ($scopeFiles !== null) {
            $scopedAnalyses = [];

            foreach ($scopeFiles as $scopeFile) {
                $scopeFile = Path::normalise($scopeFile, canonicalise: true);

                if (isset($this->analyses[$scopeFile])) {
                    $scopedAnalyses[$scopeFile] = $this->analyses[$scopeFile];
                }
            }

            $this->analyses = $scopedAnalyses;
        }
    }

    /** @return array<string, FileAnalysis> Keyed by the normalised, canonical file path. */
    public function analyses(): array
    {
        return $this->analyses;
    }

    /**
     * @param array<string, FileAnalysis> $analyses
     * @return array<string, FileAnalysis>
     */
    private function normaliseAnalyses(array $analyses): array
    {
        $normalisedAnalyses = [];

        foreach ($analyses as $file => $analysis) {
            $normalisedAnalyses[Path::normalise($file, canonicalise: true)] = $analysis;
        }

        return $normalisedAnalyses;
    }

    /**
     * @param list<array{int, string}> $nonCanonicalKeywordConstants Keyword constant spellings the
     *                                                               analysis-node traversal recorded
     *                                                               for the file; the provider never
     *                                                               walks the AST for them itself.
     * @param list<array{int, string, int|float}> $numericLiterals Numeric literals recorded by the
     *                                                               same analysis-node traversal.
     * @param array<string, true>|null $localFunctions Lower-cased namespaced names of the functions
     *                                                 the file declares unconditionally, as the same
     *                                                 traversal collected them; null makes the
     *                                                 provider gather them from the AST itself.
     * @param list<array{int, string}> $attributesWithEmptyParentheses Attributes spelling `()` without
     *                                                                 an argument, recorded by the same
     *                                                                 analysis-node traversal.
     */
    public function analyse(
        string $file,
        array $nonCanonicalKeywordConstants = [],
        array $numericLiterals = [],
        ?array $localFunctions = null,
        array $attributesWithEmptyParentheses = [],
    ): FileAnalysis {
        $file = Path::normalise($file, canonicalise: true);

        if (isset($this->analyses[$file])) {
            return $this->analyses[$file];
        }

        $code        = $this->contents($file);
        $ast         = array_key_exists($file, $this->asts) ? $this->asts[$file] : $this->parse($file);
        $hasValidAst = $this->validAsts[$file];
        $fileState   = [
            'declaresSymbols' => false,
            'hasSideEffects'  => false,
            'sideEffectLine'  => 1,
        ];

        if ($hasValidAst) {
            $ast                  = $this->resolvedAst($file, $ast ?? []);
            $this->localFunctions = $localFunctions ?? UnconditionallyDeclaredFunctions::names($ast);
            $fileState            = $this->fileState($ast);
            $this->localFunctions = [];
        }

        $fileAnalysis = new FileAnalysis(
            file: $file,
            hasUtf8Bom: Utf8Encoding::hasBom($code),
            hasValidUtf8: Utf8Encoding::isValid($code),
            invalidPhpTagLine: $this->invalidPhpTagLines[$file],
            hasValidAst: $hasValidAst,
            declaresSymbols: $fileState['declaresSymbols'],
            hasSideEffects: $fileState['hasSideEffects'],
            sideEffectLine: $fileState['sideEffectLine'],
            nonCanonicalKeywordConstants: $nonCanonicalKeywordConstants,
            numericLiterals: $numericLiterals,
            attributesWithEmptyParentheses: $attributesWithEmptyParentheses,
        );

        $this->analyses[$file] = $fileAnalysis;
        unset($this->contents[$file], $this->invalidPhpTagLines[$file]);

        return $fileAnalysis;
    }

    /**
     * Analyses the facts the contents alone answer. The file is not parsed, so only
     * `hasUtf8Bom` and `hasValidUtf8` are known and every AST fact keeps its empty value.
     */
    public function analyseContents(string $file): FileAnalysis
    {
        $code = (string) file_get_contents($file);

        return new FileAnalysis(
            file: Path::normalise($file, canonicalise: true),
            hasUtf8Bom: Utf8Encoding::hasBom($code),
            hasValidUtf8: Utf8Encoding::isValid($code),
            invalidPhpTagLine: null,
            hasValidAst: false,
            declaresSymbols: false,
            hasSideEffects: false,
            sideEffectLine: 1,
        );
    }

    /** @return array<Node>|null */
    public function ast(string $file, bool $retainForAnalysis = true): ?array
    {
        if (! $retainForAnalysis) {
            try {
                return $this->parser()->parse((string) file_get_contents($file));
            } catch (Error) {
                return null;
            }
        }

        $file = Path::normalise($file, canonicalise: true);

        if (array_key_exists($file, $this->asts)) {
            return $this->asts[$file];
        }

        if (isset($this->analyses[$file])) {
            return null;
        }

        return $this->parse($file);
    }

    /**
     * The token stream of the file {@see ast()} parsed last, for the facts an
     * AST does not carry. PHP-Parser keeps it until its next parse, so it is
     * read right after ast(); the provider itself retains no token arrays.
     *
     * @return array<Token>
     */
    public function tokens(): array
    {
        return $this->parser()->getTokens();
    }

    private function parser(): Parser
    {
        return $this->parser ??= (new ParserFactory())->createForNewestSupportedVersion();
    }

    /**
     * Parses an already normalised file that has neither a cached AST nor an
     * analysis, recording its AST, validity and invalid PHP tag line in one pass.
     *
     * @return array<Node>|null
     */
    private function parse(string $file): ?array
    {
        $code    = $this->contents($file);
        $ast     = null;
        $isValid = true;

        try {
            $ast = $this->parser()->parse($code);
        } catch (Error) {
            $isValid = false;
        }

        $this->asts[$file]               = $ast;
        $this->validAsts[$file]          = $isValid;
        $this->invalidPhpTagLines[$file] = $this->invalidPhpTagLineForCode($code);

        return $ast;
    }

    /**
     * Replaces the cached AST of $file with the one returned by a traversal
     * that already ran {@see NameResolver}, so {@see analyse()} works on the
     * same name-resolved nodes without walking the file again.
     *
     * @param array<Node> $ast
     */
    public function replaceResolvedAst(string $file, array $ast): void
    {
        $file = Path::normalise($file, canonicalise: true);

        $this->asts[$file]         = $ast;
        $this->resolvedAsts[$file] = true;
    }

    /**
     * Standalone callers never traverse the AST themselves, so names are
     * resolved here once; the analyser supplies an already resolved AST via
     * {@see replaceResolvedAst()} and skips this walk.
     *
     * @param array<Node> $ast
     * @return array<Node>
     */
    private function resolvedAst(string $file, array $ast): array
    {
        if ($ast === [] || isset($this->resolvedAsts[$file])) {
            return $ast;
        }

        $ast = (new NodeTraverser(new NameResolver()))->traverse($ast);

        $this->asts[$file]         = $ast;
        $this->resolvedAsts[$file] = true;

        return $ast;
    }

    public function releaseAst(string $file): void
    {
        // Nothing to release when no file was parsed or read, e.g. every analysis was supplied at construction.
        if ($this->asts !== [] || $this->contents !== []) {
            $file = Path::normalise($file, canonicalise: true);

            unset(
                $this->asts[$file],
                $this->validAsts[$file],
                $this->resolvedAsts[$file],
                $this->contents[$file],
                $this->invalidPhpTagLines[$file],
            );
        }
    }

    public function hasUtf8Bom(string $file): bool
    {
        $file = Path::normalise($file, canonicalise: true);

        return $this->analyses[$file]->hasUtf8Bom ?? Utf8Encoding::hasBom($this->contents($file));
    }

    public function hasValidUtf8(string $file): bool
    {
        $file = Path::normalise($file, canonicalise: true);

        return $this->analyses[$file]->hasValidUtf8 ?? Utf8Encoding::isValid($this->contents($file));
    }

    public function invalidPhpTagLine(string $file): ?int
    {
        $file = Path::normalise($file, canonicalise: true);

        if (isset($this->analyses[$file])) {
            return $this->analyses[$file]->invalidPhpTagLine;
        }

        if (! array_key_exists($file, $this->invalidPhpTagLines)) {
            $this->parse($file);
        }

        return $this->invalidPhpTagLines[$file];
    }

    /**
     * Must be called right after parsing $code, while the parser still holds its tokens.
     * A file that opens with a well-formed `<?php` tag and contains no other `<?`
     * cannot hold an invalid tag, which skips the token walk for the common case.
     */
    private function invalidPhpTagLineForCode(string $code): ?int
    {
        if (
            str_starts_with($code, '<?php')
            && ($code === '<?php' || str_contains(" \t\n\r\v\f", $code[5]))
            && substr_count($code, '<?') === 1
        ) {
            return null;
        }

        foreach ($this->parser()->getTokens() as $token) {
            $id = $token->id;

            // What follows `__halt_compiler();` is raw data PHP never parses.
            if ($id === T_HALT_COMPILER) {
                break;
            }

            if ($id !== T_OPEN_TAG && $id !== T_INLINE_HTML) {
                continue;
            }

            $invalidLine = $this->invalidPhpTagLineForToken($id, $token->text, $token->line);

            if ($invalidLine !== null) {
                return $invalidLine;
            }
        }

        return null;
    }

    private function invalidPhpTagLineForToken(int $id, string $text, int $tokenLine): ?int
    {
        if ($id === T_OPEN_TAG) {
            return preg_match('/^<\?php(?:\s|$)/', $text) === 1 ? null : $tokenLine;
        }

        if (($tagOffset = InlineHtmlOpeningTagMatcher::invalidInlineHtmlTagOffset($text)) === null) {
            return null;
        }

        return $tokenLine + substr_count(substr($text, 0, $tagOffset), "\n");
    }

    /** @param string $file An already normalised path. */
    private function contents(string $file): string
    {
        return $this->contents[$file] ??= (string) file_get_contents($file);
    }

    /**
     * @param array<Node> $nodes
     * @return array{declaresSymbols: bool, hasSideEffects: bool, sideEffectLine: int}
     */
    private function fileState(array $nodes): array
    {
        $declaresSymbols = false;
        $hasSideEffects  = false;
        $sideEffectLine  = 1;

        foreach ($nodes as $node) {
            if ($declaresSymbols && $hasSideEffects) {
                break;
            }

            if (($node instanceof Namespace_ || $node instanceof Declare_) && $node->stmts !== null) {
                $state           = $this->fileState($node->stmts);
                $declaresSymbols = $declaresSymbols || $state['declaresSymbols'];

                if (! $hasSideEffects && $state['hasSideEffects']) {
                    $sideEffectLine = $state['sideEffectLine'];
                }

                $hasSideEffects = $hasSideEffects || $state['hasSideEffects'];

                continue;
            }

            if ($this->isSymbolDeclaration($node)) {
                $declaresSymbols = true;

                // A define() argument can itself be effectful, e.g. define('X', include 'config.php').
                if ($node instanceof Expression) {
                    $argumentSideEffectLine = $this->intrinsicSideEffectLineInExpression($node->expr);

                    if ($argumentSideEffectLine !== null) {
                        if (! $hasSideEffects) {
                            $sideEffectLine = $argumentSideEffectLine;
                        }

                        $hasSideEffects = true;
                    }
                }

                continue;
            }

            if ($this->isNeutralStatement($node)) {
                continue;
            }

            if ($node instanceof If_) {
                $conditionSideEffectLine = $this->intrinsicSideEffectLineInExpression($node->cond);

                if ($declaresSymbols && $conditionSideEffectLine !== null) {
                    $hasSideEffects = true;
                    $sideEffectLine = $conditionSideEffectLine;

                    break;
                }

                $branchStmts = $node->stmts;
                foreach ($node->elseifs as $elseif) {
                    $elseifSideEffectLine = $this->intrinsicSideEffectLineInExpression($elseif->cond);
                    if ($elseifSideEffectLine !== null) {
                        $conditionSideEffectLine = $conditionSideEffectLine === null
                            ? $elseifSideEffectLine
                            : min($conditionSideEffectLine, $elseifSideEffectLine);
                    }

                    foreach ($elseif->stmts as $stmt) {
                        $branchStmts[] = $stmt;
                    }
                }

                if ($node->else instanceof Else_) {
                    foreach ($node->else->stmts as $stmt) {
                        $branchStmts[] = $stmt;
                    }
                }

                $state           = $this->fileState($branchStmts);
                $declaresSymbols = $declaresSymbols || $state['declaresSymbols'];
                if ($conditionSideEffectLine !== null) {
                    $state['sideEffectLine'] = $state['hasSideEffects']
                        ? min($conditionSideEffectLine, $state['sideEffectLine'])
                        : $conditionSideEffectLine;
                    $state['hasSideEffects'] = true;
                }

                if (! $hasSideEffects && $state['hasSideEffects']) {
                    $sideEffectLine = $state['sideEffectLine'];
                }

                $hasSideEffects = $hasSideEffects || $state['hasSideEffects'];
                continue;
            }

            if (! $hasSideEffects) {
                $sideEffectLine = $node->getStartLine();
            }

            $hasSideEffects = true;
        }

        return [
            'declaresSymbols' => $declaresSymbols,
            'hasSideEffects'  => $hasSideEffects,
            'sideEffectLine'  => $sideEffectLine,
        ];
    }

    /**
     * Detect syntax that intrinsically causes side effects. Determining whether an
     * arbitrary call is effectful requires semantic analysis and is intentionally out of scope.
     */
    private function intrinsicSideEffectLineInExpression(Expr $expr): ?int
    {
        $nodes          = [$expr];
        $sideEffectLine = null;

        for ($index = 0; isset($nodes[$index]); ++$index) {
            $node = $nodes[$index];

            if ($node instanceof Expr && $this->isIntrinsicSideEffectExpression($node)) {
                $sideEffectLine = $sideEffectLine === null
                    ? $node->getStartLine()
                    : min($sideEffectLine, $node->getStartLine());

                // Descendants start on or after this node's line, so they cannot lower the minimum.
                continue;
            }

            if ($node instanceof FunctionLike || $node instanceof ClassLike) {
                continue;
            }

            foreach ($node->getSubNodeNames() as $subNodeName) {
                $subNode = $node->{$subNodeName};

                if ($subNode instanceof Node) {
                    $nodes[] = $subNode;
                    continue;
                }

                if (! is_array($subNode)) {
                    continue;
                }

                foreach ($subNode as $childNode) {
                    if ($childNode instanceof Node) {
                        $nodes[] = $childNode;
                    }
                }
            }
        }

        return $sideEffectLine;
    }

    private function isIntrinsicSideEffectExpression(Expr $expr): bool
    {
        return $expr instanceof Assign
            || $expr instanceof AssignOp
            || $expr instanceof AssignRef
            || $expr instanceof Eval_
            || $expr instanceof Include_
            || $expr instanceof PostDec
            || $expr instanceof PostInc
            || $expr instanceof PreDec
            || $expr instanceof PreInc
            || $expr instanceof Print_
            || $expr instanceof ShellExec
            || $expr instanceof Throw_
            || $expr instanceof Exit_
            // PHP 8.4 generalized exit/die (e.g. named arguments) parse as FuncCall instead of Exit_
            || $this->isGlobalFunctionCall($expr, 'exit')
            || $this->isGlobalFunctionCall($expr, 'die');
    }

    private function isSymbolDeclaration(Node $stmt): bool
    {
        return $stmt instanceof ClassLike
            || $stmt instanceof Function_
            || $stmt instanceof Const_
            || $this->isDefineCall($stmt)
            || $this->isConditionalDefineStatement($stmt);
    }

    /**
     * A top-level `define('CONST', ...)` call declares a constant symbol under PSR-1,
     * mirroring PHP_CodeSniffer's PSR1.Files.SideEffects sniff. Method calls such as
     * `$obj->define(...)` or `Foo::define(...)` are not FuncCall nodes, so they never match.
     */
    private function isDefineCall(Node $stmt): bool
    {
        return $stmt instanceof Expression && $this->isGlobalFunctionCall($stmt->expr, 'define');
    }

    /**
     * Whether $expr calls the global built-in $function on the name-resolved AST. An
     * imported `use function Vendor\define` resolved to a fully qualified name that no
     * longer reads as `define`. An unqualified call inside a namespace keeps its name
     * and falls back to the global built-in as PHP does at runtime, unless the file
     * declares that function in the namespace itself. A partial application, such as
     * `define('X', ?)` or `define(...)`, only creates a closure: it calls nothing.
     */
    private function isGlobalFunctionCall(Expr $expr, string $function): bool
    {
        if (
            ! $expr instanceof FuncCall
            || ! $expr->name instanceof Name
            || $expr->name->toLowerString() !== $function
            || $expr->isPartialFunctionApplication()
        ) {
            return false;
        }

        $namespacedName = $expr->name->getAttribute('namespacedName');

        return ! $namespacedName instanceof Name || ! isset($this->localFunctions[$namespacedName->toLowerString()]);
    }

    /** `defined('X') || define('X', ...)` and `!defined('X') && define('X', ...)` patterns */
    private function isConditionalDefineStatement(Node $stmt): bool
    {
        if (! $stmt instanceof Expression) {
            return false;
        }

        $expr = $stmt->expr;

        if (
            ! ($expr instanceof BooleanOr || $expr instanceof LogicalOr
            || $expr instanceof BooleanAnd || $expr instanceof LogicalAnd)
        ) {
            return false;
        }

        return ($this->isDefineFuncCall($expr->right) && $this->isDefinedCondition($expr->left))
            || ($this->isDefineFuncCall($expr->left) && $this->isDefinedCondition($expr->right));
    }

    private function isDefineFuncCall(Expr $expr): bool
    {
        return $this->isGlobalFunctionCall($expr, 'define');
    }

    private function isDefinedCondition(Expr $expr): bool
    {
        if ($this->isGlobalFunctionCall($expr, 'defined')) {
            return true;
        }

        if ($expr instanceof BooleanNot) {
            return $this->isDefinedCondition($expr->expr);
        }

        if (
            $expr instanceof BooleanAnd || $expr instanceof LogicalAnd
            || $expr instanceof BooleanOr || $expr instanceof LogicalOr
        ) {
            return $this->isDefinedCondition($expr->left) && $this->isDefinedCondition($expr->right);
        }

        return false;
    }

    private function isNeutralStatement(Node $stmt): bool
    {
        return $stmt instanceof Declare_
            || $stmt instanceof Use_
            || $stmt instanceof GroupUse
            || $stmt instanceof Nop
            || ($stmt instanceof InlineHTML && (trim($stmt->value) === '' || $this->isShebangLine($stmt)));
    }

    /**
     * PHP skips a `#!` line that opens a file, whether the file is run or
     * included, so it is never output. Only that first line is skipped:
     * anything but whitespace after it is still inline HTML.
     */
    private function isShebangLine(InlineHTML $inlineHtml): bool
    {
        return $inlineHtml->getStartFilePos() === 0
            && preg_match('/^#![^\n]*(?:\n\s*)?$/D', $inlineHtml->value) === 1;
    }
}
