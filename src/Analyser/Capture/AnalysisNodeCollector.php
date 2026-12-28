<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\Capture;

use Boundwize\StructArmed\Analyser\AnonymousClassNode;
use Boundwize\StructArmed\Analyser\AnonymousFunctionNode;
use Boundwize\StructArmed\Analyser\Capture\CollectorState\ClassLikeAnalysis;
use Boundwize\StructArmed\Analyser\Capture\CollectorState\FileReferenceAnalysis;
use Boundwize\StructArmed\Analyser\Capture\CollectorState\FileSyntaxAnalysis;
use Boundwize\StructArmed\Analyser\Capture\CollectorState\FunctionLikeAnalysis;
use Boundwize\StructArmed\Analyser\Capture\CollectorState\MethodAnalysis;
use Boundwize\StructArmed\Analyser\Capture\CollectorState\NamespaceAnalysis;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\ClassSignature;
use Boundwize\StructArmed\Analyser\ConstantNode;
use Boundwize\StructArmed\Analyser\EnumCaseNode;
use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Analyser\FunctionNode;
use Boundwize\StructArmed\Analyser\MethodNode;
use Boundwize\StructArmed\Analyser\PhpDoc\SimplePhpDocParser;
use Boundwize\StructArmed\Analyser\PropertyNode;
use Boundwize\StructArmed\LayerResolver\LayerResolverInterface;
use Boundwize\StructArmed\Util\PhpParser\AnonymousClassParentheses;
use Boundwize\StructArmed\Util\PhpParser\EmptyParentheses;
use Boundwize\StructArmed\Util\PhpParser\EnumCaseLine;
use Boundwize\StructArmed\Util\PhpParser\ObjectBoundAnonymousFunction;
use Boundwize\StructArmed\Util\PhpParser\UnconditionallyDeclaredFunctions;
use Boundwize\StructArmed\Util\PhpParser\VisibilityFlagChecker;
use PhpParser\Comment\Doc;
use PhpParser\ConstExprEvaluationException;
use PhpParser\ConstExprEvaluator;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Attribute;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\AssignOp\Coalesce as AssignCoalesce;
use PhpParser\Node\Expr\BinaryOp\BooleanAnd;
use PhpParser\Node\Expr\BinaryOp\BooleanOr;
use PhpParser\Node\Expr\BinaryOp\Coalesce;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\BinaryOp\Identical;
use PhpParser\Node\Expr\BinaryOp\LogicalAnd;
use PhpParser\Node\Expr\BinaryOp\LogicalOr;
use PhpParser\Node\Expr\BinaryOp\Minus;
use PhpParser\Node\Expr\BinaryOp\NotIdentical;
use PhpParser\Node\Expr\BinaryOp\Pipe;
use PhpParser\Node\Expr\BinaryOp\Plus;
use PhpParser\Node\Expr\BooleanNot;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\ConstFetch;
use PhpParser\Node\Expr\Empty_;
use PhpParser\Node\Expr\Eval_;
use PhpParser\Node\Expr\Exit_;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\Include_;
use PhpParser\Node\Expr\Isset_;
use PhpParser\Node\Expr\List_;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\NullsafePropertyFetch;
use PhpParser\Node\Expr\Print_;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\ShellExec;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Ternary;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\FunctionLike;
use PhpParser\Node\Identifier;
use PhpParser\Node\IntersectionType;
use PhpParser\Node\MatchArm;
use PhpParser\Node\Name;
use PhpParser\Node\Name\FullyQualified;
use PhpParser\Node\NullableType;
use PhpParser\Node\Param;
use PhpParser\Node\Scalar\Float_;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\MagicConst\Namespace_ as NamespaceMagicConst;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt;
use PhpParser\Node\Stmt\Case_;
use PhpParser\Node\Stmt\Catch_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Do_;
use PhpParser\Node\Stmt\Echo_;
use PhpParser\Node\Stmt\ElseIf_;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\Expression;
use PhpParser\Node\Stmt\For_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Function_;
use PhpParser\Node\Stmt\GroupUse;
use PhpParser\Node\Stmt\If_;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Switch_;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\Node\Stmt\TryCatch;
use PhpParser\Node\Stmt\Unset_;
use PhpParser\Node\Stmt\Use_;
use PhpParser\Node\Stmt\While_;
use PhpParser\Node\UnionType;
use PhpParser\Node\VarLikeIdentifier;
use PhpParser\NodeVisitor;
use PhpParser\NodeVisitorAbstract;
use PhpParser\Token;
use WeakReference;

use function array_change_key_case;
use function array_diff_key;
use function array_intersect_key;
use function array_key_exists;
use function array_keys;
use function array_pop;
use function array_push;
use function count;
use function end;
use function in_array;
use function is_finite;
use function is_int;
use function is_string;
use function preg_match;
use function sprintf;
use function str_contains;
use function str_starts_with;
use function strcasecmp;
use function strlen;
use function strpos;
use function strtolower;
use function substr;

use const T_ELSE;

/**
 * Collects every analysis node from a file's AST: ClassNodes (with their
 * anonymous-class, file-reference, and instantiation side data), FunctionNodes,
 * and AnonymousFunctionNodes.
 *
 * enterNode() returns NodeVisitor::DONT_TRAVERSE_CHILDREN for a `use`
 * statement. It stops every visitor from traversing the children, so only
 * the last visitor may return it: keep the collector last.
 *
 * @internal
 *
 * @phpstan-type TraversalShortcut bool|array{enter: bool, children: list<string>}
 */
final class AnalysisNodeCollector extends NodeVisitorAbstract
{
    /**
     * The traversal shortcuts: node classes with their single-node child
     * properties in PHP-Parser order. Unlisted classes use the full traversal.
     * A class may be listed only while all of this holds:
     *
     * - NameResolver::enterNode() does no work on it: a shortcut node is
     *   entered through AnalysisNodeVisitor::enterShortcutNode(), which
     *   calls the collector only.
     * - Each listed property holds one node, a scalar or null, never a list
     *   of nodes. Scalar/null values are ignored, including a plain
     *   variable's string name.
     * - A property left out never holds a node that has a handler here or
     *   in the NameResolver.
     *
     * getTraversalShortcuts() derives callbacks from the collector's dispatch
     * lists, so adding a handler does not require updating this table: a
     * class with a leave handler falls back to the full traversal.
     *
     * @var array<class-string<Node>, list<string>>
     */
    private const TRAVERSAL_CHILDREN = [
        Identifier::class        => [],
        VarLikeIdentifier::class => [],
        Name::class              => [],
        FullyQualified::class    => [],
        String_::class           => [],
        Int_::class              => [],
        Float_::class            => [],
        Variable::class          => ['name'],
        Arg::class               => ['value'],
        ArrayItem::class         => ['key', 'value'],
        Expression::class        => ['expr'],
        Return_::class           => ['expr'],
        Assign::class            => ['var', 'expr'],
        PropertyFetch::class     => ['var', 'name'],
        ArrayDimFetch::class     => ['var', 'dim'],
        BooleanNot::class        => ['expr'],
        Identical::class         => ['left', 'right'],
        NotIdentical::class      => ['left', 'right'],
        Plus::class              => ['left', 'right'],
        Minus::class             => ['left', 'right'],
    ];

    private const SUPERGLOBALS = [
        '_GET'     => true,
        '_POST'    => true,
        '_REQUEST' => true,
        '_SESSION' => true,
        '_COOKIE'  => true,
        '_SERVER'  => true,
        '_ENV'     => true,
        '_FILES'   => true,
        'GLOBALS'  => true,
    ];

    private const KEYWORD_CONSTANTS = [
        'true'  => true,
        'false' => true,
        'null'  => true,
    ];

    /**
     * A string value shaped like a (possibly namespaced) class name, e.g.
     * 'App\Contract' or 'stdClass'. Such values can reach `new $class` or
     * `instanceof $class` at runtime, so they count as references.
     */
    private const CLASS_LIKE_STRING_PATTERN =
        '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+)*+\z/';

    /**
     * The method part of a static callable string, e.g. 'run' in
     * 'App\Handler::run'.
     */
    private const METHOD_NAME_PATTERN = '/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+\z/';

    /**
     * A docblock tag at the start of a line, e.g. `@api`; %s is the tag name.
     */
    private const DOC_BLOCK_TAG_PATTERN = '#^[/*\s]*@%s(?![\w-])#m';

    /**
     * Marks the name string passed to function_exists(): the check probes for
     * a function, it does not use it, so the string is not a reference.
     */
    private const FUNCTION_EXISTS_CHECK_ATTRIBUTE = 'structarmedFunctionExistsCheck';

    /**
     * Marks a concatenation that is an operand of another one: the outer
     * concatenation collects the value, see collectConcatReference().
     */
    private const CONCAT_OPERAND_ATTRIBUTE = 'structarmedConcatOperand';

    /** The value a concatenation operand resolved to, read by the outer concatenation. */
    private const CONCAT_VALUE_ATTRIBUTE = 'structarmedConcatValue';

    /**
     * Marks the fully-qualified name of a function call or constant fetch: it
     * is still a dependency, but not a use of a class of that name.
     */
    private const NON_CLASS_NAME_ATTRIBUTE = 'structarmedNonClassName';

    /**
     * Method names of the ReflectionClass object-construction APIs. Calling
     * one chained on a `new ReflectionClass(<resolvable class name>)` receiver
     * instantiates the reflected class.
     */
    private const REFLECTION_CONSTRUCTION_METHODS = [
        'newinstance'                   => true,
        'newinstanceargs'               => true,
        'newinstancewithoutconstructor' => true,
        'newlazyghost'                  => true,
        'newlazyproxy'                  => true,
    ];

    /**
     * Nodes that only contribute metrics on enter: bit 1 counts a complexity
     * branch, bit 2 opens a nesting level. Dispatch reads these flags straight
     * from ENTER_NODES, before the scope and dependency handlers.
     *
     * `elseif`, `else`, `case`, `catch` and `finally` belong to their enclosing
     * structure, so they open no nesting level of their own. `switch` and
     * `try` open a level but their branches supply the complexity increments.
     */
    private const CONTROL_FLOW_NODES = [
        If_::class                   => 3,
        ElseIf_::class               => 1,
        For_::class                  => 3,
        Foreach_::class              => 3,
        While_::class                => 3,
        Do_::class                   => 3,
        Switch_::class               => 2,
        TryCatch::class              => 2,
        Case_::class                 => 1,
        Catch_::class                => 1,
        Ternary::class               => 1,
        BooleanAnd::class            => 1,
        BooleanOr::class             => 1,
        LogicalAnd::class            => 1,
        LogicalOr::class             => 1,
        Coalesce::class              => 1,
        AssignCoalesce::class        => 1,
        NullsafeMethodCall::class    => 1,
        NullsafePropertyFetch::class => 1,
        MatchArm::class              => 1,
    ];

    /**
     * Node classes that map to a fixed language-construct name. Exit_ and
     * Include_ are handled separately: their names depend on node data.
     */
    private const LANGUAGE_CONSTRUCT_NODES = [
        Echo_::class  => 'echo',
        Print_::class => 'print',
        Isset_::class => 'isset',
        Empty_::class => 'empty',
        Unset_::class => 'unset',
        Eval_::class  => 'eval',
        List_::class  => 'list',
    ];

    /**
     * Class-like member statements collected on enter, see collectMember().
     * Enum cases are collected on leaving the enum instead, see
     * collectEnumCases().
     */
    private const MEMBER_NODES = [
        Property::class   => true,
        ClassConst::class => true,
        TraitUse::class   => true,
    ];

    /**
     * Every node class enterNode() acts on: the scope-tracking statements,
     * function-likes, and everything collectNodeAnalysis() records. The
     * parser only ever instantiates these exact classes, so a single ::class
     * hash lookup lets the large majority of nodes (identifiers, arguments,
     * most scalars, assignments, ...) return before any instanceof check.
     */
    private const ENTER_NODES = self::CONTROL_FLOW_NODES
        + self::LANGUAGE_CONSTRUCT_NODES
        + self::MEMBER_NODES
        + [
            Namespace_::class     => true,
            Use_::class           => true,
            GroupUse::class       => true,
            Function_::class      => true,
            Class_::class         => true,
            Interface_::class     => true,
            Trait_::class         => true,
            Enum_::class          => true,
            ClassMethod::class    => true,
            Closure::class        => true,
            ArrowFunction::class  => true,
            String_::class        => true,
            Concat::class         => true,
            Int_::class           => true,
            Float_::class         => true,
            FullyQualified::class => true,
            ConstFetch::class     => true,
            Variable::class       => true,
            FuncCall::class       => true,
            Pipe::class           => true,
            Exit_::class          => true,
            ShellExec::class      => true,
            Include_::class       => true,
            Attribute::class      => true,
        ];

    /**
     * Every node class leaveNode() acts on, see ENTER_NODES.
     */
    private const LEAVE_NODES = [
        Closure::class            => true,
        ArrowFunction::class      => true,
        New_::class               => true,
        Concat::class             => true,
        StaticCall::class         => true,
        MethodCall::class         => true,
        NullsafeMethodCall::class => true,
        FuncCall::class           => true,
        Pipe::class               => true,
        ClassMethod::class        => true,
        Property::class           => true,
        Function_::class          => true,
        Class_::class             => true,
        Interface_::class         => true,
        Trait_::class             => true,
        Enum_::class              => true,
    ];

    /**
     * Node classes visited only for the file references and instantiations:
     * a run that does not collect those leaves them out of ENTER_NODES and
     * LEAVE_NODES, so they return on the first lookup.
     */
    private const REFERENCE_ONLY_NODES = [
        String_::class => true,
        Concat::class  => true,
        New_::class    => true,
    ];

    /** @var array<class-string<Node>, true|int|string> The node classes enterNode() acts on in this run */
    private readonly array $enterNodes;

    /** @var array<class-string<Node>, true> The node classes leaveNode() acts on in this run */
    private readonly array $leaveNodes;

    /** @var list<ClassNode> */
    private array $classNodes = [];

    /** @var list<AnonymousClassNode> */
    private array $anonymousClassNodes = [];

    /** @var list<FunctionNode> */
    private array $functionNodes = [];

    /** @var list<AnonymousFunctionNode> */
    private array $anonymousFunctionNodes = [];

    /** @var array<string, list<string>> */
    private array $fileReferences = [];

    /**
     * Separator of a deferred instantiation marker, `<keyword>@<class-like>`,
     * recorded when `new self()`, `new static()`, or `new parent()` cannot be
     * resolved to a class name until every class has been collected. The `@`
     * cannot occur in a class name, so a marker never collides with a real
     * instantiation target.
     *
     * @see deferredInstantiationMarker()
     * @see parseDeferredInstantiationMarker()
     */
    private const DEFERRED_MARKER_SEPARATOR = '@';

    /**
     * Prefix of a function fallback marker, `?<namespaced function>`, recorded
     * as a file reference and a node's function call for an unqualified call
     * in a namespace whose function is not declared in the same file. PHP
     * calls the namespaced function when it exists and the global one
     * otherwise, which is only known once every function has been collected.
     * The `?` cannot occur in a name, so a marker never collides with a real
     * reference.
     *
     * @see parseFunctionFallbackMarker()
     */
    private const FUNCTION_FALLBACK_MARKER_PREFIX = '?';

    /** Resolved function references cannot collide with class-like names. */
    private const FUNCTION_REFERENCE_PREFIX = '!';

    /** A name in a string can refer to both a class-like and a callable function. */
    private const STRING_REFERENCE_PREFIX = '@';

    /** @var array<string, list<string>> */
    private array $fileInstantiations = [];

    private readonly ConstExprEvaluator $constExprEvaluator;

    /** Only set when docblock dependencies are collected. */
    private readonly ?SimplePhpDocParser $simplePhpDocParser;

    private NamespaceAnalysis $namespaceAnalysis;

    private FileReferenceAnalysis $fileReferenceAnalysis;

    private FileSyntaxAnalysis $fileSyntaxAnalysis;

    /**
     * Each class-like left in the current file with the facts collected
     * while traversing it and, for an anonymous class, the named scopes
     * declaring it — innermost class-like name, innermost function name —
     * read once its node is built.
     *
     * @var list<array{ClassLike, ClassLikeAnalysis, string|null, string|null}>
     */
    private array $fileClassLikes = [];

    /** @var list<ClassLikeAnalysis> */
    private array $activeClassLikeAnalyses = [];

    /** @var list<MethodAnalysis> Innermost method last */
    private array $activeMethodAnalyses = [];

    /** @var list<FunctionLikeAnalysis> */
    private array $activeFunctionLikeAnalyses = [];

    /**
     * Every function-like entered in the current file, in source order. Their
     * nodes are built in afterTraverse(), once every function declared in the
     * file is known and unqualified function calls can be resolved.
     *
     * @var list<FunctionLikeAnalysis>
     */
    private array $fileFunctionLikeAnalyses = [];

    /**
     * @param bool $withFileAnalysis Whether to record the facts only file-analysis
     *                               rules read ({@see getNonCanonicalKeywordConstants()},
     *                               {@see getLargeNumericLiterals()},
     *                               {@see getAttributesWithEmptyParentheses()}); an
     *                               architecture-only run never reads them
     * @param bool $withFileReferences Whether to collect the per-file references and
     *                                 instantiations ({@see getFileReferences()},
     *                                 {@see getFileInstantiations()}); only the rules
     *                                 that track class-like or function usage read them.
     *                                 Without it, the nodes and bookkeeping that only
     *                                 feed them are skipped, not just their result
     * @param bool $withDocblockDependencies Whether the fully qualified class-like names in the
     *                                       docblock types of class-likes and their members
     *                                       count as dependencies, see
     *                                       {@see collectDocblockDependencies()}
     */
    public function __construct(
        private readonly LayerResolverInterface $layerResolver,
        private readonly bool $withFileAnalysis = true,
        private readonly bool $withSignatures = false,
        private readonly bool $withFileReferences = true,
        bool $withDocblockDependencies = false,
    ) {
        // The fallback reaches the collector weakly: a bound callable would tie
        // the collector and its evaluator into a cycle, which is never freed
        // while the cycle collector is disabled during analysis.
        $collector = WeakReference::create($this);

        $this->constExprEvaluator = new ConstExprEvaluator(
            static fn (Expr $expr): ?string => $collector->get()?->evaluateClassNameFetch($expr)
        );
        $this->simplePhpDocParser = $withDocblockDependencies ? new SimplePhpDocParser() : null;
        $this->initGroupedAnalysis();

        $this->enterNodes = $withFileReferences
            ? self::ENTER_NODES
            : array_diff_key(self::ENTER_NODES, self::REFERENCE_ONLY_NODES);
        $this->leaveNodes = $withFileReferences
            ? self::LEAVE_NODES
            : array_diff_key(self::LEAVE_NODES, self::REFERENCE_ONLY_NODES);
    }

    /**
     * A boolean describes a leaf: true enters it, false skips it entirely.
     * Child-bearing nodes retain their entry flag and ordered child properties.
     *
     * @return array<class-string<Node>, TraversalShortcut>
     */
    public function getTraversalShortcuts(): array
    {
        $shortcuts = [];

        // A leave handler requires the full callback lifecycle.
        foreach (array_diff_key(self::TRAVERSAL_CHILDREN, $this->leaveNodes) as $nodeClass => $children) {
            $enter = isset($this->enterNodes[$nodeClass]);

            $shortcuts[$nodeClass] = $children === []
                ? $enter
                : ['enter' => $enter, 'children' => $children];
        }

        return $shortcuts;
    }

    /** @param array<Token> $tokens The file's token stream, for the facts its AST does not carry */
    public function setCurrentFile(string $file, array $tokens = []): void
    {
        $this->initGroupedAnalysis($file, $tokens);

        $this->fileClassLikes             = [];
        $this->activeClassLikeAnalyses    = [];
        $this->activeMethodAnalyses       = [];
        $this->activeFunctionLikeAnalyses = [];
        $this->fileFunctionLikeAnalyses   = [];
    }

    /** @param array<Token> $tokens */
    private function initGroupedAnalysis(string $file = '', array $tokens = []): void
    {
        $this->namespaceAnalysis     = new NamespaceAnalysis();
        $this->fileReferenceAnalysis = new FileReferenceAnalysis();
        $this->fileSyntaxAnalysis    = new FileSyntaxAnalysis($file, $tokens);
    }

    /** @return list<ClassNode> */
    public function getClassNodes(): array
    {
        return $this->classNodes;
    }

    /** @return list<FunctionNode> */
    public function getFunctionNodes(): array
    {
        return $this->functionNodes;
    }

    /** @return list<AnonymousFunctionNode> */
    public function getAnonymousFunctionNodes(): array
    {
        return $this->anonymousFunctionNodes;
    }

    /** @return list<AnonymousClassNode> */
    public function getAnonymousClassNodes(): array
    {
        return $this->anonymousClassNodes;
    }

    /**
     * Plain names refer to class-likes. Resolved and fallback function
     * references carry their own markers. A name in a string has one
     * marker shared by both usage checks.
     *
     * @return array<string, list<string>>
     */
    public function getFileReferences(): array
    {
        return $this->fileReferences;
    }

    /**
     * Keyword constants of the file traversed last that are not spelled in
     * lowercase, see MustUseLowercaseKeywordConstantRule.
     *
     * @return list<array{int, string}>
     */
    public function getNonCanonicalKeywordConstants(): array
    {
        return $this->fileSyntaxAnalysis->nonCanonicalKeywordConstants;
    }

    /**
     * Numeric literals of at least {@see FileAnalysis::LARGE_NUMERIC_LITERAL_MINIMUM}
     * of the file traversed last, as [line, spelling as written, evaluated value].
     *
     * @return list<array{int, string, int|float}>
     */
    public function getLargeNumericLiterals(): array
    {
        return $this->fileSyntaxAnalysis->largeNumericLiterals;
    }

    /**
     * Attributes of the file traversed last that spell `()` although they pass
     * no argument, see AttributeMayNotHaveEmptyParenthesesRule.
     *
     * @return list<array{int, string}>
     */
    public function getAttributesWithEmptyParentheses(): array
    {
        return $this->fileSyntaxAnalysis->attributesWithEmptyParentheses;
    }

    /**
     * Lower-cased namespaced names of the functions the file traversed last
     * declares unconditionally, see {@see UnconditionallyDeclaredFunctions}.
     *
     * @return array<string, true>
     */
    public function getFileFunctions(): array
    {
        return $this->fileReferenceAnalysis->declaredFunctions;
    }

    /**
     * Class-like instantiations (`new X`, with self/static/parent resolved to
     * the class names they target), per file. `new` on an abstract class is
     * fatal, so these are what an extended class needs to stay concrete.
     *
     * `new parent()` inside a trait is recorded as a marker instead, see
     * {@see traitFromParentMarker()}.
     *
     * @return array<string, list<string>>
     */
    public function getFileInstantiations(): array
    {
        return $this->fileInstantiations;
    }

    /**
     * Drops the references and instantiations collected so far, once the
     * extractor has merged them into the run-wide sets.
     */
    public function releaseFileReferences(): void
    {
        $this->fileReferences     = [];
        $this->fileInstantiations = [];
    }

    /**
     * Marker recorded in place of a class name for `new <keyword>()` whose
     * target depends on classes not yet collected: `self`, `static`, and
     * `parent` inside a trait resolve against each class using the trait,
     * and `static` inside a class also covers its descendants.
     *
     * @param 'self'|'static'|'parent' $keyword
     */
    public static function deferredInstantiationMarker(string $keyword, string $classLikeName): string
    {
        return $keyword . self::DEFERRED_MARKER_SEPARATOR . $classLikeName;
    }

    /**
     * The keyword and class-like name carried by a deferred instantiation
     * marker, or null when the instantiation is a plain class name.
     *
     * @return array{0: 'self'|'static'|'parent', 1: string}|null
     */
    public static function parseDeferredInstantiationMarker(string $instantiation): ?array
    {
        $separatorPosition = strpos($instantiation, self::DEFERRED_MARKER_SEPARATOR);

        if ($separatorPosition === false) {
            return null;
        }

        $keyword = substr($instantiation, 0, $separatorPosition);

        if (! in_array($keyword, ['self', 'static', 'parent'], true)) {
            return null;
        }

        return [$keyword, substr($instantiation, $separatorPosition + 1)];
    }

    /**
     * The namespaced function name carried by a function fallback marker, or
     * null when the reference is a plain name.
     */
    public static function parseFunctionFallbackMarker(string $reference): ?string
    {
        return str_starts_with($reference, self::FUNCTION_FALLBACK_MARKER_PREFIX)
            ? substr($reference, strlen(self::FUNCTION_FALLBACK_MARKER_PREFIX))
            : null;
    }

    public static function parseClassReference(string $reference): ?string
    {
        return match ($reference[0] ?? '') {
            self::STRING_REFERENCE_PREFIX => substr($reference, 1),
            self::FUNCTION_REFERENCE_PREFIX, self::FUNCTION_FALLBACK_MARKER_PREFIX => null,
            default => $reference,
        };
    }

    /** The resolved function name carried by a file reference, or null. */
    public static function parseFunctionReference(string $reference): ?string
    {
        return match ($reference[0] ?? '') {
            self::FUNCTION_REFERENCE_PREFIX, self::STRING_REFERENCE_PREFIX => substr($reference, 1),
            default => null,
        };
    }

    public function enterNode(Node $node): ?int
    {
        $nodeAnalysis = $this->enterNodes[$node::class] ?? null;

        if ($nodeAnalysis === null) {
            return null;
        }

        // Control flow records only metrics: skip the scope/dependency dispatch
        // below, including the statement checks for each loop and condition.
        if (is_int($nodeAnalysis)) {
            if (($nodeAnalysis & 2) !== 0) {
                $this->collectNestingDepth($node);
            }

            if (($nodeAnalysis & 1) !== 0) {
                foreach ($this->activeMethodAnalyses as $activeMethodAnalysis) {
                    $activeMethodAnalysis->cyclomaticComplexity++;
                }

                $activeFunctionLikeCount = count($this->activeFunctionLikeAnalyses);

                if ($activeFunctionLikeCount > 0) {
                    $this->activeFunctionLikeAnalyses[$activeFunctionLikeCount - 1]->cyclomaticComplexity++;
                }
            }

            return null;
        }

        // This ordering is about the instanceof tests in this method, not the
        // traversal: the traverser still enters a statement before the
        // expressions inside it. Variable is the most frequent node class, so
        // testing it first spares every variable the Stmt and FunctionLike
        // checks and the collectNodeAnalysis() call. Only `$this` and
        // superglobals are recorded; outside a class-like or function-like
        // scope both handlers record nothing, so no scope check is needed.
        if ($node instanceof Variable) {
            if ($node->name === 'this') {
                $this->markThisUsage();
            } elseif (is_string($node->name) && isset(self::SUPERGLOBALS[$node->name])) {
                $this->addSuperglobal('$' . $node->name);
            }

            return null;
        }

        // The scope-tracking node types are all statements, so the far more
        // frequent expression/name/identifier nodes skip their checks with a
        // single instanceof.
        if ($node instanceof Stmt) {
            if ($node instanceof Namespace_) {
                $this->namespaceAnalysis = new NamespaceAnalysis((string) $node->name);

                return null;
            }

            if ($node instanceof Use_) {
                foreach ($node->uses as $use) {
                    $name = $use->name->toString();

                    $this->namespaceAnalysis->uses[$name] = true;

                    if ($node->type === Use_::TYPE_NORMAL) {
                        $this->namespaceAnalysis->classUses[$name] = true;

                        if ($this->simplePhpDocParser instanceof SimplePhpDocParser) {
                            $this->namespaceAnalysis->classAliases[$use->getAlias()->toLowerString()] = $name;
                        }
                    } elseif ($node->type === Use_::TYPE_FUNCTION) {
                        $this->namespaceAnalysis->functionAliases[$use->getAlias()->toLowerString()] = $name;
                    }
                }

                return NodeVisitor::DONT_TRAVERSE_CHILDREN;
            }

            if ($node instanceof GroupUse) {
                $prefix = $node->prefix->toString();

                foreach ($node->uses as $use) {
                    $name = $prefix . '\\' . $use->name->toString();

                    $this->namespaceAnalysis->uses[$name] = true;

                    // A typed group (`use function A\{b, c}`) types the group,
                    // a mixed one (`use A\{B, function c}`) each item.
                    $type = $node->type === Use_::TYPE_UNKNOWN ? $use->type : $node->type;

                    if ($type === Use_::TYPE_NORMAL) {
                        $this->namespaceAnalysis->classUses[$name] = true;

                        if ($this->simplePhpDocParser instanceof SimplePhpDocParser) {
                            $this->namespaceAnalysis->classAliases[$use->getAlias()->toLowerString()] = $name;
                        }
                    } elseif ($type === Use_::TYPE_FUNCTION) {
                        $this->namespaceAnalysis->functionAliases[$use->getAlias()->toLowerString()] = $name;
                    }
                }

                return NodeVisitor::DONT_TRAVERSE_CHILDREN;
            }

            if ($node instanceof Function_) {
                $this->startFunctionLikeAnalysis($node);

                return null;
            }

            if ($node instanceof ClassLike) {
                $this->startClassLikeAnalysis($node);

                if ($this->simplePhpDocParser instanceof SimplePhpDocParser) {
                    $this->collectDocblockDependencies($this->simplePhpDocParser, $node);
                }

                return null;
            }

            if ($node instanceof ClassMethod) {
                $this->activeMethodAnalyses[] = new MethodAnalysis(
                    $node->name->toLowerString(),
                    $node->isStatic(),
                    count($this->activeClassLikeAnalyses) + count($this->activeFunctionLikeAnalyses),
                );

                if ($this->simplePhpDocParser instanceof SimplePhpDocParser) {
                    $this->collectDocblockDependencies($this->simplePhpDocParser, $node);

                    // A promoted parameter documents the property it declares.
                    foreach ($node->params as $param) {
                        if ($param->isPromoted()) {
                            $this->collectDocblockDependencies($this->simplePhpDocParser, $param);
                        }
                    }
                }

                return null;
            }

            if (isset(self::MEMBER_NODES[$node::class])) {
                $this->collectMember($node);

                return null;
            }
        } elseif ($node instanceof Closure || $node instanceof ArrowFunction) {
            $this->startFunctionLikeAnalysis($node);

            return null;
        }

        $this->collectNodeAnalysis($node);

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if (! isset($this->leaveNodes[$node::class])) {
            return null;
        }

        // Both instantiation handlers run on leave, once the NameResolver
        // has resolved the nested name nodes (e.g. Base::class inside the
        // class expression). They only match expressions, and ClassMethod /
        // ClassLike are statements, so one instanceof splits the two groups.
        if ($node instanceof Expr) {
            if ($node instanceof Closure || $node instanceof ArrowFunction) {
                $this->finishFunctionLikeAnalysis();

                return null;
            }

            // Instantiations are tracked separately from plain references:
            // `new` on an abstract class is fatal, so instantiation is the one
            // usage that requires an extended class to stay concrete — type
            // hints, instanceof checks, and ::class constants all keep working
            // once a class becomes abstract.
            if ($node instanceof New_) {
                $this->collectInstantiation($node);

                return null;
            }

            // Left after its operands, once the NameResolver has resolved
            // the names of the `X::class` operands.
            if ($node instanceof Concat) {
                $this->collectConcatReference($node);

                return null;
            }

            // A partially applied Closure::bind() binds the anonymous function
            // that fills its placeholder: `Closure::bind(?, $object)(fn () => 42)`
            // or `(fn () => 42) |> Closure::bind(?, $object)`. The partial
            // application may itself be partially applied, which nests the
            // invocations: `Closure::bind(?, ?)(?, $object)(fn () => 42)`. Left
            // after the NameResolver has resolved the class name of the static call.
            if ($node instanceof FuncCall) {
                if ($node->name instanceof StaticCall || $node->name instanceof FuncCall) {
                    $this->collectPartialObjectBindingRequirement($node);
                }

                return null;
            }

            if ($node instanceof Pipe) {
                $this->collectPartialObjectBindingRequirement($node);

                return null;
            }

            // The exact-class LEAVE_NODES filter and the returns above leave
            // only these three call nodes on this path.
            /** @phpstan-var StaticCall|MethodCall|NullsafeMethodCall $node */
            $this->collectObjectBindingRequirement($node);

            if ($node instanceof StaticCall) {
                $this->collectImplicitThisMethodCall($node);

                return null;
            }

            // A ReflectionClass construction call instantiates the reflected
            // class when the reflection target is statically resolvable. The
            // `new` receiver is checked first: it is the rare shape, so the
            // common method call skips the name lowering entirely.
            if (
                $node->var instanceof New_
                && $this->withFileReferences
                && $node->name instanceof Identifier
                && isset(self::REFLECTION_CONSTRUCTION_METHODS[$node->name->toLowerString()])
            ) {
                $this->collectReflectionInstantiation($node->var);
            }

            return null;
        }

        if ($node instanceof ClassMethod) {
            $this->finishMethodAnalysis($node);

            return null;
        }

        // Left after its hooks, once the NameResolver has resolved their
        // parameter types; the rest of the property is collected on enter.
        if ($node instanceof Property) {
            $analysis = $this->declaringClassLikeAnalysis();

            if ($this->withSignatures && $analysis instanceof ClassLikeAnalysis) {
                $this->collectSetHookSignatures($analysis, $node);
            }

            return null;
        }

        if ($node instanceof Function_) {
            $this->finishFunctionLikeAnalysis();

            return null;
        }

        // Every remaining LEAVE_NODES entry is a class-like statement.
        /** @phpstan-var ClassLike $node */

        if ($node instanceof Enum_) {
            $this->collectEnumCases($node);
        }

        /** @var ClassLikeAnalysis $analysis */
        $analysis = array_pop($this->activeClassLikeAnalyses);

        // Anonymous classes never become ClassNodes, but the class they
        // extend, the interfaces they implement, and the traits they use
        // are still used within the scanned paths, and their members and
        // body facts are collected like a named class's.
        if ($node instanceof Class_ && $node->isAnonymous()) {
            // Its own (nameless) entry is already popped, so the innermost
            // active names are the named scopes declaring it; they also
            // resolve its layer, as they do for an anonymous function.
            $this->fileClassLikes[] = [
                $node,
                $analysis,
                $this->innermostActiveClassLikeName(),
                $this->innermostActiveFunctionName(),
            ];
        } else {
            $this->fileClassLikes[] = [$node, $analysis, null, null];
        }

        return null;
    }

    /** @param Node[] $nodes */
    public function afterTraverse(array $nodes): null
    {
        $this->fileReferenceAnalysis->declaredFunctions = UnconditionallyDeclaredFunctions::names($nodes);

        foreach ($this->fileClassLikes as [$classLike, $analysis, $enclosingClassName, $enclosingFunctionName]) {
            if ($classLike instanceof Class_ && $classLike->isAnonymous()) {
                $this->collectAnonymousClass($classLike, $analysis, $enclosingClassName, $enclosingFunctionName);
            } else {
                $this->collectClassLike($classLike, $analysis);
            }
        }

        foreach ($this->fileFunctionLikeAnalyses as $fileFunctionLikeAnalysis) {
            $this->collectFunctionLike($fileFunctionLikeAnalysis);
        }

        if ($this->withFileReferences) {
            // A fallback marker stands for this file's calls of its short name,
            // so a global function also called by resolved name here is
            // referenced by name.
            $globalFunctionCalls = array_intersect_key(
                $this->fileReferenceAnalysis->globalFunctionCalls,
                $this->fileReferenceAnalysis->fallbackNames
            );

            foreach ($globalFunctionCalls as $globalFunctionCall) {
                $this->fileReferenceAnalysis->references[self::FUNCTION_REFERENCE_PREFIX . $globalFunctionCall] = true;
            }

            if ($this->fileReferenceAnalysis->references !== []) {
                $this->fileReferences[$this->fileSyntaxAnalysis->file] = array_keys(
                    $this->fileReferenceAnalysis->references,
                );
            }

            if ($this->fileReferenceAnalysis->instantiations !== []) {
                $this->fileInstantiations[$this->fileSyntaxAnalysis->file] = array_keys(
                    $this->fileReferenceAnalysis->instantiations,
                );
            }
        }

        $this->fileReferenceAnalysis->fallbackNames       = [];
        $this->fileReferenceAnalysis->globalFunctionCalls = [];
        $this->fileReferenceAnalysis->references          = [];
        $this->fileReferenceAnalysis->instantiations      = [];

        $this->fileClassLikes             = [];
        $this->activeClassLikeAnalyses    = [];
        $this->activeMethodAnalyses       = [];
        $this->activeFunctionLikeAnalyses = [];
        $this->fileFunctionLikeAnalyses   = [];

        // Every token-dependent fact is collected by now; dropping the reference
        // here keeps this file's tokens from outliving the next file's parse.
        $this->fileSyntaxAnalysis->tokens = [];

        return null;
    }

    /**
     * A named class-like seeds its dependencies with the namespace imports.
     * An anonymous class does not: like a function-like's, its file's imports
     * belong to the file (and the named class-like declaring it), not to it.
     */
    private function startClassLikeAnalysis(ClassLike $classLike): void
    {
        $methodStaticFlags = [];

        foreach ($classLike->stmts as $stmt) {
            if ($stmt instanceof ClassMethod) {
                $methodStaticFlags[$stmt->name->toLowerString()] = $stmt->isStatic();
            }
        }

        $classLikeName = $classLike->name instanceof Identifier
            ? $this->resolveClassName($classLike)
            : null;

        $parent = $classLike instanceof Class_ && $classLike->extends instanceof Name
            ? $classLike->extends->toString()
            : null;

        // nothing extends it and it has no contract of its own to keep
        $isStandaloneFinalClass = $classLike instanceof Class_
            && $classLike->isFinal()
            && $parent === null
            && $classLike->implements === [];

        $classLikeAnalysis = new ClassLikeAnalysis(
            $classLike instanceof Interface_,
            $classLikeName,
            $this->createClassLikeScope($classLike, $classLikeName, $parent),
            $methodStaticFlags,
            count($this->activeFunctionLikeAnalyses),
            $parent,
            ! $isStandaloneFinalClass,
        );

        if ($classLikeName !== null) {
            $classLikeAnalysis->dependencies      = $this->namespaceAnalysis->uses;
            $classLikeAnalysis->classDependencies = $this->namespaceAnalysis->classUses;
        }

        $this->activeClassLikeAnalyses[] = $classLikeAnalysis;
    }

    /**
     * The analysis of the class-like declaring the member being entered: the
     * innermost active class-like, named or anonymous.
     */
    private function declaringClassLikeAnalysis(): ?ClassLikeAnalysis
    {
        $analysis = end($this->activeClassLikeAnalyses);

        return $analysis instanceof ClassLikeAnalysis ? $analysis : null;
    }

    /**
     * Members other than methods carry no body facts, so they are recorded
     * completely the moment the traverser enters them.
     */
    private function collectMember(Stmt $stmt): void
    {
        $analysis = $this->declaringClassLikeAnalysis();

        if (! $analysis instanceof ClassLikeAnalysis) {
            return;
        }

        if ($this->simplePhpDocParser instanceof SimplePhpDocParser) {
            $this->collectDocblockDependencies($this->simplePhpDocParser, $stmt);
        }

        if ($stmt instanceof Property) {
            $visibility            = $this->resolveVisibilityName($stmt);
            $hasExplicitVisibility = VisibilityFlagChecker::hasExplicitVisibilityFlag($stmt->flags);

            foreach ($stmt->props as $prop) {
                if ($this->withSignatures) {
                    $this->collectSignatures(
                        $analysis,
                        $stmt->type,
                        (string) $prop->name,
                        ClassSignature::PROPERTY,
                        $visibility
                    );
                }

                $analysis->properties[] = new PropertyNode(
                    name:                 (string) $prop->name,
                    visibility:           $visibility,
                    hasExplicitVisibility: $hasExplicitVisibility,
                    line:                 $prop->getStartLine(),
                );
            }

            return;
        }

        if ($stmt instanceof ClassConst) {
            $visibility            = $this->resolveVisibilityName($stmt);
            $hasExplicitVisibility = VisibilityFlagChecker::hasExplicitVisibilityFlag($stmt->flags);

            foreach ($stmt->consts as $const) {
                if ($this->withSignatures) {
                    $this->collectSignatures(
                        $analysis,
                        $stmt->type,
                        (string) $const->name,
                        ClassSignature::CONSTANT,
                        $visibility
                    );
                }

                $analysis->constants[] = new ConstantNode(
                    name:                 (string) $const->name,
                    visibility:           $visibility,
                    hasExplicitVisibility: $hasExplicitVisibility,
                    line:                 $const->getStartLine(),
                );
            }

            return;
        }

        if ($stmt instanceof TraitUse && ! $analysis->isInterface) {
            foreach ($stmt->traits as $trait) {
                $analysis->traits[] = $trait->toString();
            }
        }
    }

    /**
     * A set hook may accept a wider type than its property declares, so an
     * explicitly typed hook parameter is recorded as a parameter of its own,
     * under the visibility the property is set with. A get hook, and a set
     * hook without a typed parameter, take the property's type, which is
     * recorded with the property, or the promoted parameter, itself.
     */
    private function collectSetHookSignatures(ClassLikeAnalysis $classLikeAnalysis, Property|Param $node): void
    {
        if ($node->hooks === []) {
            return;
        }

        $visibility = match (true) {
            $node->isPrivateSet()   => 'private',
            $node->isProtectedSet() => 'protected',
            default                 => $this->resolveVisibilityName($node),
        };

        // only a set hook takes a parameter
        foreach ($node->hooks as $hook) {
            foreach ($hook->params as $param) {
                $this->collectSignatures(
                    $classLikeAnalysis,
                    $param->type,
                    $param->var instanceof Variable && is_string($param->var->name) ? $param->var->name : '',
                    ClassSignature::PARAM,
                    $visibility
                );
            }
        }
    }

    /**
     * Collected on leaving the enum, while its scope is still active: by then
     * the NameResolver has resolved every name in the case values, and a case
     * value may reference an enum constant declared after the case.
     */
    private function collectEnumCases(Enum_ $enum): void
    {
        /** @var ClassLikeAnalysis $analysis The enum's own analysis */
        $analysis  = $this->declaringClassLikeAnalysis();
        $enumCases = [];
        $constants = [];

        foreach ($enum->stmts as $stmt) {
            if ($stmt instanceof EnumCase) {
                $enumCases[] = $stmt;
            } elseif ($stmt instanceof ClassConst) {
                foreach ($stmt->consts as $const) {
                    $constants[$const->name->toString()] = $const->value;
                }
            }
        }

        $evaluator = $constants === []
            ? $this->constExprEvaluator
            : $this->createEnumConstantEvaluator($constants);

        foreach ($enumCases as $enumCase) {
            if ($this->simplePhpDocParser instanceof SimplePhpDocParser) {
                $this->collectDocblockDependencies($this->simplePhpDocParser, $enumCase);
            }

            $analysis->enumCases[] = new EnumCaseNode(
                name:       (string) $enumCase->name,
                line:       $enumCase->getStartLine(),
                value:      $this->resolveEnumCaseValue($enumCase->expr, $evaluator),
                sharesLine: EnumCaseLine::sharesLine($this->fileSyntaxAnalysis->tokens, $enumCase),
            );
        }
    }

    /**
     * An evaluator that also resolves the enum's own constants, fetched as
     * `self::X` or by the enum's own name, in any casing. Each is evaluated at
     * most once; a constant is dropped from the list before its evaluation, so
     * a reference cycle back to it, or a fetch after its evaluation failed,
     * stays unresolved like any unknown constant.
     *
     * @param array<string, Expr> $constants The enum's constant expressions, by name
     */
    private function createEnumConstantEvaluator(array $constants): ConstExprEvaluator
    {
        $enumName = (string) $this->declaringClassLikeAnalysis()?->name;
        $values   = [];

        // The evaluator's own fallback reaches it weakly, for the same reason
        // as the collector's evaluator. The reference is re-pointed at the new
        // evaluator once it exists.
        $evaluatorReference = WeakReference::create($this->constExprEvaluator);

        $evaluator = new ConstExprEvaluator(function (Expr $expr) use (
            &$evaluatorReference,
            &$constants,
            &$values,
            $enumName,
        ): mixed {
            if (
                $expr instanceof ClassConstFetch
                && $expr->class instanceof Name
                && $expr->name instanceof Identifier
                && strcasecmp((string) $this->resolveClassLikeName($expr->class), $enumName) === 0
            ) {
                $name = $expr->name->toString();

                if (array_key_exists($name, $values)) {
                    return $values[$name];
                }

                if (isset($constants[$name])) {
                    $constant = $constants[$name];
                    unset($constants[$name]);

                    return $values[$name] = $evaluatorReference->get()?->evaluateDirectly($constant);
                }
            }

            return $this->evaluateClassNameFetch($expr);
        });

        $evaluatorReference = WeakReference::create($evaluator);

        return $evaluator;
    }

    /**
     * Unlike a class-like, a function-like does not seed its dependencies
     * with the namespace imports: a file may declare hundreds of functions,
     * and its imports belong to the file, not to each of them. Only what the
     * signature and body reference is recorded.
     */
    private function startFunctionLikeAnalysis(Function_|Closure|ArrowFunction $functionLike): void
    {
        $functionLikeAnalysis = new FunctionLikeAnalysis(
            $functionLike,
            $this->innermostActiveClassLikeName(),
            $functionLike instanceof Function_
                ? $this->resolveFunctionDeclarationName($functionLike)
                : $this->innermostActiveFunctionName(),
            count($this->activeClassLikeAnalyses) + count($this->activeFunctionLikeAnalyses) + 1,
        );

        $this->activeFunctionLikeAnalyses[] = $functionLikeAnalysis;
        $this->fileFunctionLikeAnalyses[]   = $functionLikeAnalysis;
    }

    private function collectObjectBindingRequirement(StaticCall|MethodCall|NullsafeMethodCall $call): void
    {
        $anonymousFunction = $call instanceof StaticCall
            ? ObjectBoundAnonymousFunction::fromStaticCall($call)
            : ObjectBoundAnonymousFunction::fromMethodCall($call);

        if ($anonymousFunction instanceof Closure || $anonymousFunction instanceof ArrowFunction) {
            $this->setRequiresObjectBinding($anonymousFunction, true);
        }
    }

    /**
     * Calls are left innermost first, so the verdict of an outer call lands
     * last and replaces the one of the partial application it invokes:
     * `Closure::bind(?, ?)(fn () => 42, ?)` awaits its object, and the
     * `(null)` invoking it settles that there is none.
     */
    private function collectPartialObjectBindingRequirement(FuncCall|Pipe $call): void
    {
        $binding = ObjectBoundAnonymousFunction::fromPartialApplication($call);

        if ($binding !== null) {
            $this->setRequiresObjectBinding(...$binding);
        }
    }

    private function setRequiresObjectBinding(
        Closure|ArrowFunction $anonymousFunction,
        bool $requiresObjectBinding
    ): void {
        for ($index = count($this->fileFunctionLikeAnalyses) - 1; $index >= 0; $index--) {
            $functionLikeAnalysis = $this->fileFunctionLikeAnalyses[$index];

            if ($functionLikeAnalysis->functionLike === $anonymousFunction) {
                $functionLikeAnalysis->requiresObjectBinding = $requiresObjectBinding;

                return;
            }
        }
    }

    private function innermostActiveClassLikeName(): ?string
    {
        for ($index = count($this->activeClassLikeAnalyses) - 1; $index >= 0; $index--) {
            if ($this->activeClassLikeAnalyses[$index]->name !== null) {
                return $this->activeClassLikeAnalyses[$index]->name;
            }
        }

        return null;
    }

    private function innermostActiveFunctionName(): ?string
    {
        for ($index = count($this->activeFunctionLikeAnalyses) - 1; $index >= 0; $index--) {
            $functionLike = $this->activeFunctionLikeAnalyses[$index]->functionLike;

            if ($functionLike instanceof Function_) {
                return $this->resolveFunctionDeclarationName($functionLike);
            }
        }

        return null;
    }

    /**
     * The method's complexity is final once its body has been left, so the
     * MethodNode is built here; a constructor's promoted parameters are the
     * class's properties.
     */
    private function finishMethodAnalysis(ClassMethod $classMethod): void
    {
        $methodAnalysis = array_pop($this->activeMethodAnalyses);
        $analysis       = $this->declaringClassLikeAnalysis();

        if (! $analysis instanceof ClassLikeAnalysis) {
            return;
        }

        $analysis->methods[] = new MethodNode(
            name:                 (string) $classMethod->name,
            visibility:           $this->resolveVisibilityName($classMethod),
            hasReturnType:        $classMethod->returnType instanceof Node,
            isStatic:             $classMethod->isStatic(),
            paramCount:           count($classMethod->params),
            cyclomaticComplexity: $methodAnalysis->cyclomaticComplexity ?? 1,
            lineCount:            $this->calculateLineCount($classMethod),
            hasExplicitVisibility: VisibilityFlagChecker::hasExplicitVisibilityFlag($classMethod->flags),
            line:                 $classMethod->getStartLine(),
            isMagic:              $classMethod->isMagic(),
            overridableParameterNames: $analysis->shouldCollectOverridableParameterNames
                ? $this->resolveOverridableParameterNames($classMethod)
                : [],
            nestingDepth:         $methodAnalysis->nestingDepth ?? 0,
        );

        if ($this->withSignatures) {
            $this->collectMethodSignatures($analysis, $classMethod);
        }

        if ($classMethod->name->toLowerString() !== '__construct') {
            return;
        }

        foreach ($classMethod->params as $param) {
            if (
                ! $param->isPromoted()
                || ! $param->var instanceof Variable
                || ! is_string($param->var->name)
            ) {
                continue;
            }

            $analysis->properties[] = new PropertyNode(
                name:                  $param->var->name,
                visibility:            $this->resolveVisibilityName($param),
                hasExplicitVisibility: VisibilityFlagChecker::hasExplicitVisibilityFlag($param->flags),
                line:                  $param->getStartLine(),
            );
        }
    }

    /**
     * The names a named argument can address: a variadic parameter collects
     * named arguments instead of being addressed by one, so it is left out.
     *
     * A private method and a constructor are never overridden with a
     * contract to keep, so their names are not kept.
     *
     * A final method keeps its names: it can itself override a parent method.
     *
     * @return list<string>
     */
    private function resolveOverridableParameterNames(ClassMethod $classMethod): array
    {
        if ($classMethod->isPrivate() || $classMethod->name->toLowerString() === '__construct') {
            return [];
        }

        $overridableParameterNames = [];

        foreach ($classMethod->params as $param) {
            if (! $param->variadic && $param->var instanceof Variable && is_string($param->var->name)) {
                $overridableParameterNames[] = $param->var->name;
            }
        }

        return $overridableParameterNames;
    }

    private function collectMethodSignatures(ClassLikeAnalysis $classLikeAnalysis, ClassMethod $classMethod): void
    {
        $visibility = $this->resolveVisibilityName($classMethod);

        foreach ($classMethod->params as $param) {
            $name = $param->var instanceof Variable && is_string($param->var->name) ? $param->var->name : '';

            // a promoted parameter is recorded as the property it declares, set hook
            // included, and also as a parameter when private, since callers must
            // still pass its type
            if ($param->isPromoted()) {
                $this->collectSignatures(
                    $classLikeAnalysis,
                    $param->type,
                    $name,
                    ClassSignature::PROPERTY,
                    $this->resolveVisibilityName($param),
                    true
                );
                $this->collectSetHookSignatures($classLikeAnalysis, $param);

                if (! $param->isPrivate()) {
                    continue;
                }
            }

            $this->collectSignatures(
                $classLikeAnalysis,
                $param->type,
                $name,
                ClassSignature::PARAM,
                $visibility,
                $param->isPromoted()
            );
        }

        $this->collectSignatures(
            $classLikeAnalysis,
            $classMethod->returnType,
            $classMethod->name->toString(),
            ClassSignature::METHOD,
            $visibility
        );
    }

    private function collectSignatures(
        ClassLikeAnalysis $classLikeAnalysis,
        ?Node $type,
        string $name,
        string $kind,
        string $visibility,
        bool $isPromoted = false,
    ): void {
        if ($type instanceof Name) {
            // `parent` exposes the direct parent class just as its name would;
            // self and static name the class-like itself, which exposes nothing
            $typeName = match (true) {
                ! $type->isSpecialClassName()        => $type->toString(),
                $type->toLowerString() === 'parent' => $classLikeAnalysis->parent,
                default                              => null,
            };

            if ($typeName !== null) {
                $classLikeAnalysis->signatures[] = new ClassSignature(
                    $typeName,
                    $name,
                    $kind,
                    $visibility,
                    $type->getStartLine(),
                    $isPromoted
                );
            }

            return;
        }

        if ($type instanceof NullableType) {
            $this->collectSignatures($classLikeAnalysis, $type->type, $name, $kind, $visibility, $isPromoted);

            return;
        }

        if ($type instanceof UnionType || $type instanceof IntersectionType) {
            foreach ($type->types as $innerType) {
                $this->collectSignatures($classLikeAnalysis, $innerType, $name, $kind, $visibility, $isPromoted);
            }
        }
    }

    /**
     * Roll a completed function-like's body facts into its lexical parent.
     * Class-like facts are still collected directly during traversal, so a
     * top-level function-like has no additional merge target here.
     */
    private function finishFunctionLikeAnalysis(): void
    {
        $activeCount = count($this->activeFunctionLikeAnalyses);

        if ($activeCount === 0) {
            return;
        }

        $functionLikeAnalysis = array_pop($this->activeFunctionLikeAnalyses);

        if ($activeCount === 1) {
            return;
        }

        $parent = $this->activeFunctionLikeAnalyses[$activeCount - 2];

        array_push($parent->functionCallNames, ...$functionLikeAnalysis->functionCallNames);

        $parent->dependencies       += $functionLikeAnalysis->dependencies;
        $parent->classDependencies  += $functionLikeAnalysis->classDependencies;
        $parent->superglobals       += $functionLikeAnalysis->superglobals;
        $parent->languageConstructs += $functionLikeAnalysis->languageConstructs;

        if ($functionLikeAnalysis->cyclomaticComplexity > 1) {
            $parent->cyclomaticComplexity += $functionLikeAnalysis->cyclomaticComplexity - 1;
        }
    }

    private function collectNodeAnalysis(Node $node): void
    {
        if ($node instanceof Int_ || $node instanceof Float_) {
            if (! $this->withFileAnalysis) {
                return;
            }

            if ($node->value < FileAnalysis::LARGE_NUMERIC_LITERAL_MINIMUM) {
                return;
            }

            $rawValue = $node->getAttribute('rawValue');

            // Parser-created scalar nodes always carry rawValue. Programmatic
            // nodes may not, and non-finite floats cannot be cache-serialized.
            if (
                is_string($rawValue)
                && ($node instanceof Int_ || is_finite($node->value))
            ) {
                $this->fileSyntaxAnalysis->largeNumericLiterals[] = [$node->getStartLine(), $rawValue, $node->value];
            }

            return;
        }

        // A concatenation spells one string, so its literal operands are
        // fragments of a name, not names on their own. Entered before its
        // operands, it keeps them from the String_ branch below; the whole
        // value is collected on leave, see collectConcatReference(). The name
        // passed to function_exists() stays a probe at every nesting level.
        if ($node instanceof Concat) {
            $isFunctionExistsCheck = $node->hasAttribute(self::FUNCTION_EXISTS_CHECK_ATTRIBUTE);

            foreach ([$node->left, $node->right] as $operand) {
                if ($operand instanceof String_) {
                    $operand->setAttribute(self::FUNCTION_EXISTS_CHECK_ATTRIBUTE, true);
                } elseif ($operand instanceof Concat) {
                    $operand->setAttribute(
                        $isFunctionExistsCheck ? self::FUNCTION_EXISTS_CHECK_ATTRIBUTE : self::CONCAT_OPERAND_ATTRIBUTE,
                        true
                    );
                }
            }

            return;
        }

        // A class-name-shaped string literal may feed `new $class`,
        // `$obj instanceof $class`, class_exists(), container ids, and so on.
        // Whether it appears inside a class-like or in procedural code, treat
        // it as a file-level reference so the named class-like stays alive.
        if ($node instanceof String_) {
            if (! $node->hasAttribute(self::FUNCTION_EXISTS_CHECK_ATTRIBUTE)) {
                $this->collectStringReference($node->value);
            }

            return;
        }

        if ($node instanceof FullyQualified) {
            $name = $node->toString();

            if (isset(self::KEYWORD_CONSTANTS[strtolower($name)])) {
                return;
            }

            if (
                $this->activeClassLikeAnalyses === []
                && $this->withFileReferences
                && ! $node->hasAttribute(self::NON_CLASS_NAME_ATTRIBUTE)
            ) {
                // Outside any class-like scope — procedural functions and
                // top-level statements — a class-like reference still keeps
                // the referenced class-like alive.
                $this->fileReferenceAnalysis->references[$name] = true;
            }

            $this->addDependency($name, ! $node->hasAttribute(self::NON_CLASS_NAME_ATTRIBUTE));

            return;
        }

        // Entered before its name, so the FullyQualified branch above sees
        // the mark.
        if ($node instanceof ConstFetch) {
            $name = $node->name;
            $name->setAttribute(self::NON_CLASS_NAME_ATTRIBUTE, true);

            if ($this->withFileAnalysis) {
                $this->collectKeywordConstant($name);
            }

            if ($this->activeClassLikeAnalyses !== [] && ! isset(self::KEYWORD_CONSTANTS[$name->toLowerString()])) {
                // An unqualified fetch in a namespace is not a FullyQualified
                // node: PHP fetches the namespaced constant when it exists and
                // the global one otherwise, which is not known here, so both
                // candidates are recorded.
                $namespacedName = $name->getAttribute('namespacedName');
                $constant       = $name->toString();

                foreach ($this->activeClassLikeAnalyses as $activeClassLikeAnalysis) {
                    if ($namespacedName instanceof Name) {
                        $activeClassLikeAnalysis->constantFetches[$namespacedName->toString()] = true;
                    }

                    $activeClassLikeAnalysis->constantFetches[$constant] = true;
                }
            }

            return;
        }

        if ($node instanceof FuncCall) {
            $name = $node->name;

            if (! $name instanceof Name) {
                // An immediately invoked `function_exists(?)('name')` or
                // `function_exists(...)('name')` still only probes its name.
                if ($this->withFileReferences && $this->isOpenFunctionExistsCheck($name)) {
                    $node->getArg('function', 0)?->value->setAttribute(self::FUNCTION_EXISTS_CHECK_ATTRIBUTE, true);
                }

                return;
            }

            $name->setAttribute(self::NON_CLASS_NAME_ATTRIBUTE, true);

            $functionName = $name->toLowerString();

            // Entered before its arguments, so the name string is marked before
            // the String_ branch sees it — also outside any scope, where a
            // top-level `if (! function_exists(...))` guard usually sits. A name
            // bound by a partial application is still only probed, once the
            // closure runs; a placeholder is no argument, so nothing is marked.
            if ($functionName === 'function_exists' && $this->withFileReferences) {
                $node->getArg('function', 0)?->value->setAttribute(self::FUNCTION_EXISTS_CHECK_ATTRIBUTE, true);
            }

            if ($this->activeClassLikeAnalyses === [] && $this->activeFunctionLikeAnalyses === []) {
                // A top-level call is only ever a file reference.
                if (! $this->withFileReferences) {
                    return;
                }

                // Inside a function-like the call is one of that scope's
                // function calls instead: recorded here as well, a function
                // calling only itself by resolved name would keep itself alive.
                if ($name instanceof FullyQualified) {
                    $this->fileReferenceAnalysis->references[
                        self::FUNCTION_REFERENCE_PREFIX . $name->toString()
                    ] = true;

                    return;
                }

                // A top-level unqualified call in a namespace is not a
                // FullyQualified node, so it is recorded here as a fallback
                // marker, keeping the function PHP calls alive.
                $namespacedName = $name->getAttribute('namespacedName');

                if ($namespacedName instanceof Name) {
                    $this->addFunctionFallback($name, $namespacedName);
                }

                return;
            }

            // PHP 8.4 generalized exit/die (e.g. named arguments) parse as
            // FuncCall instead of Exit_, but remain language constructs
            if ($functionName === 'exit' || $functionName === 'die') {
                $this->addLanguageConstruct($functionName);
            } else {
                $this->addFunctionCallName($name);
            }

            return;
        }

        // Entered before its operands, so the name piped into
        // `function_exists(?)` or `function_exists(...)` is marked as a probe
        // before the String_ and Concat branches see it.
        if ($node instanceof Pipe) {
            if ($this->withFileReferences && $this->isOpenFunctionExistsCheck($node->right)) {
                $node->left->setAttribute(self::FUNCTION_EXISTS_CHECK_ATTRIBUTE, true);
            }

            return;
        }

        // An attribute on a global constant (`#[Deprecated] const A = 1;`) is
        // the one attribute outside every scope, and is still collected.
        if (
            $this->activeClassLikeAnalyses === []
            && $this->activeFunctionLikeAnalyses === []
            && ! $node instanceof Attribute
        ) {
            return;
        }

        // The backtick operator is identical to shell_exec(), so a ban on that
        // function covers it too.
        if ($node instanceof ShellExec) {
            $this->addFunctionCallName(new FullyQualified('shell_exec'));

            return;
        }

        if ($node instanceof Exit_) {
            $this->addLanguageConstruct(
                $node->getAttribute('kind') === Exit_::KIND_DIE
                    ? 'die'
                    : 'exit'
            );

            return;
        }

        if ($node instanceof Include_) {
            $this->addLanguageConstruct(match ($node->type) {
                Include_::TYPE_REQUIRE      => 'require',
                Include_::TYPE_INCLUDE_ONCE => 'include_once',
                Include_::TYPE_REQUIRE_ONCE => 'require_once',
                default                     => 'include',
            });

            return;
        }

        // ReflectionAttribute::newInstance() instantiates the attribute class,
        // which is fatal on an abstract class, so an attribute counts as an
        // instantiation. The NameResolver resolved its name on entering the
        // node carrying the attribute.
        if ($node instanceof Attribute) {
            $attributeName = $node->name->toString();

            if ($this->withFileReferences) {
                $this->fileReferenceAnalysis->instantiations[$attributeName] = true;
            }

            if (
                $this->withFileAnalysis
                && EmptyParentheses::tokenRangeAfter(
                    $this->fileSyntaxAnalysis->tokens,
                    $node->name->getEndTokenPos(),
                ) !== null
            ) {
                $this->fileSyntaxAnalysis->attributesWithEmptyParentheses[] = [$node->getStartLine(), $attributeName];
            }

            return;
        }

        $languageConstruct = self::LANGUAGE_CONSTRUCT_NODES[$node::class] ?? null;

        if ($languageConstruct !== null) {
            $this->addLanguageConstruct($languageConstruct);
        }
    }

    /**
     * Records the nesting level a control structure opens in the body it is
     * written in: a method, a named function, or an anonymous function. Nodes
     * are entered in source order, so the structures that ended before this
     * one starts are closed here instead of on leave, and the ones still open
     * are the structures it is nested in.
     */
    private function collectNestingDepth(Node $node): void
    {
        $functionLikeCount = count($this->activeFunctionLikeAnalyses);
        $scopeCount        = count($this->activeClassLikeAnalyses) + $functionLikeCount;
        $bodyAnalysis      = $this->activeMethodAnalyses[count($this->activeMethodAnalyses) - 1] ?? null;

        // An anonymous function or class written in the method has its own
        // body, and so has a function-like outside any method.
        if ($bodyAnalysis?->scopeCount !== $scopeCount) {
            $bodyAnalysis = $this->activeFunctionLikeAnalyses[$functionLikeCount - 1] ?? null;

            // Top-level code, or a property hook of a class declared in a function.
            if ($bodyAnalysis?->scopeCount !== $scopeCount) {
                return;
            }
        }

        $start = $node->getStartFilePos();

        while (
            $bodyAnalysis->openStructureEnd !== null
            && $bodyAnalysis->openStructureEnd < $start
        ) {
            $bodyAnalysis->openStructureEnd = array_pop($bodyAnalysis->openStructureEnds);
        }

        $end = $node->getEndFilePos();

        // `else if` continues the `if` it follows, as `elseif` does. It ends
        // where that `if` ends, which spares every other `if` the token check.
        if (
            $node instanceof If_
            && $bodyAnalysis->openStructureEnd === $end
            && $this->followsElse($node)
        ) {
            return;
        }

        if ($bodyAnalysis->openStructureEnd !== null) {
            $bodyAnalysis->openStructureEnds[] = $bodyAnalysis->openStructureEnd;
        }

        $bodyAnalysis->openStructureEnd = $end;

        $depth = count($bodyAnalysis->openStructureEnds) + 1;

        if ($depth > $bodyAnalysis->nestingDepth) {
            $bodyAnalysis->nestingDepth = $depth;
        }
    }

    /**
     * Whether the `if` is written as `else if`: nothing but whitespace and
     * comments separates the two keywords. `else { if` and `else: if` nest.
     */
    private function followsElse(If_ $if): bool
    {
        $tokens   = $this->fileSyntaxAnalysis->tokens;
        $position = $if->getStartTokenPos() - 1;

        while (isset($tokens[$position]) && $tokens[$position]->isIgnorable()) {
            $position--;
        }

        return isset($tokens[$position]) && $tokens[$position]->id === T_ELSE;
    }

    /**
     * Records a `true`, `false`, or `null` fetch whose spelling is not the
     * canonical lowercase. The NameResolver has already replaced an unqualified
     * name outside a namespace with a FullyQualified clone, so whether the `\`
     * was written is read from the source span instead: it is one character
     * longer than the name. Other spellings, such as `namespace\TRUE`, are
     * out of scope.
     */
    private function collectKeywordConstant(Name $name): void
    {
        $spelling = $name->toString();

        if (isset(self::KEYWORD_CONSTANTS[$spelling])) {
            return;
        }

        $length = strlen($spelling);

        if ($length !== 4 && $length !== 5) {
            return;
        }

        $keyword = strtolower($spelling);

        if (! isset(self::KEYWORD_CONSTANTS[$keyword])) {
            return;
        }

        $spanLength = $name->getEndFilePos() - $name->getStartFilePos() + 1;

        if ($spanLength === $length + 1) {
            $spelling = '\\' . $spelling;
        } elseif ($spanLength !== $length) {
            return;
        }

        $this->fileSyntaxAnalysis->nonCanonicalKeywordConstants[] = [$name->getStartLine(), $spelling];
    }

    private function collectInstantiation(New_ $new): void
    {
        $class = $new->class;

        if ($class instanceof Name) {
            $className = $this->resolveClassLikeName($class);

            if ($className !== null) {
                $this->fileReferenceAnalysis->instantiations[$className] = true;
            }

            return;
        }

        // Anonymous classes (`new class {}`) are tracked as
        // AnonymousClassNodes; constant class expressions may still resolve
        // below. Runtime-fed dynamic instantiations (`new \$class` from a
        // parameter, unserialize(), containers) are part of the documented
        // scanned-code boundary and resolve to nothing.
        if (! $class instanceof Expr) {
            return;
        }

        // `new (X::class)` / `new ('App\X')` constant class expressions.
        $className = $this->resolveClassNameExpr($class);

        if ($className !== null) {
            $this->fileReferenceAnalysis->instantiations[$className] = true;
        }
    }

    /**
     * Resolve a class-like name node to a fully qualified name (or deferred
     * marker): either it is already fully qualified, or it is a
     * self/static/parent keyword resolved against the enclosing class-like
     * scope. Returns null when there is no scope to resolve against.
     */
    private function resolveClassLikeName(Name $name): ?string
    {
        if ($name instanceof FullyQualified) {
            return $name->toString();
        }

        // After name resolution only self, static, and parent survive as
        // plain names.
        return $this->declaringClassLikeAnalysis()?->instantiationScope[$name->toLowerString()] ?? null;
    }

    /**
     * A trait is never instantiated itself: `self`, `static`, and `parent`
     * target whichever class uses the trait, and `static` in a class also
     * targets its descendants. Both are only known once every class has been
     * collected, so those scope entries carry a marker the analyser resolves
     * later, in place of a class name.
     *
     * @return array{self: string|null, static: string|null, parent: string|null}
     */
    private function createClassLikeScope(ClassLike $classLike, ?string $classLikeName, ?string $parent): array
    {
        if ($classLikeName === null) {
            return ['self' => null, 'static' => null, 'parent' => $parent];
        }

        if ($classLike instanceof Trait_) {
            return [
                'self'   => self::deferredInstantiationMarker('self', $classLikeName),
                'static' => self::deferredInstantiationMarker('static', $classLikeName),
                'parent' => self::deferredInstantiationMarker('parent', $classLikeName),
            ];
        }

        return [
            'self'   => $classLikeName,
            'static' => self::deferredInstantiationMarker('static', $classLikeName),
            'parent' => $parent,
        ];
    }

    /**
     * Resolve `new ReflectionClass(<constant class-name expression>)` to the
     * reflected class name, or null for anything else.
     */
    private function resolveReflectionTarget(New_ $new): ?string
    {
        if (! $new->class instanceof Name) {
            return null;
        }

        if (strcasecmp($new->class->toString(), 'ReflectionClass') !== 0) {
            return null;
        }

        $firstArg = $new->args[0] ?? null;

        if (! $firstArg instanceof Arg) {
            return null;
        }

        return $this->resolveClassNameExpr($firstArg->value);
    }

    /**
     * Record the reflected class as instantiated when a construction method is
     * called chained on a `new` receiver that is a resolvable ReflectionClass.
     * Anything else — variable-held reflections, runtime-named targets —
     * records nothing: that is part of the documented scanned-code boundary.
     */
    private function collectReflectionInstantiation(New_ $new): void
    {
        $reflectionTarget = $this->resolveReflectionTarget($new);

        if ($reflectionTarget !== null) {
            $this->fileReferenceAnalysis->instantiations[$reflectionTarget] = true;
        }
    }

    /**
     * Evaluate a constant expression to a class-name string: 'App\X' literals,
     * X::class (including self/static/parent::class, which may yield a
     * deferred marker), and concatenations of those. Anything depending on
     * runtime values resolves to null.
     */
    private function resolveClassNameExpr(Expr $expr): ?string
    {
        if (! $expr instanceof String_ && ! $expr instanceof ClassConstFetch && ! $expr instanceof Concat) {
            return null;
        }

        try {
            /** @var string $value */
            $value = $this->constExprEvaluator->evaluateSilently($expr);
        } catch (ConstExprEvaluationException) {
            return null;
        }

        $marker = self::parseDeferredInstantiationMarker($value);

        if ($marker === null) {
            $value = $this->stripLeadingNamespaceSeparator($value);
        }

        return preg_match(self::CLASS_LIKE_STRING_PATTERN, $marker[1] ?? $value) === 1
            ? $value
            : null;
    }

    /**
     * Statically resolve a backed enum case value. Returns null for a pure
     * enum case and for values that depend on symbols outside the enum
     * (global constants, other class constants), which the analyser cannot
     * evaluate.
     */
    private function resolveEnumCaseValue(?Expr $expr, ConstExprEvaluator $evaluator): int|string|null
    {
        if (! $expr instanceof Expr) {
            return null;
        }

        try {
            $value = $evaluator->evaluateSilently($expr);
        } catch (ConstExprEvaluationException) {
            return null;
        }

        return is_int($value) || is_string($value) ? $value : null;
    }

    /**
     * The constant expression evaluator's fallback: `__NAMESPACE__` and
     * `X::class` of a resolvable class name. Anything else the evaluator
     * cannot evaluate itself is unresolvable.
     *
     * @throws ConstExprEvaluationException
     */
    private function evaluateClassNameFetch(Expr $expr): string
    {
        if (
            $expr instanceof ClassConstFetch
            && $expr->name instanceof Identifier
            && $expr->name->toLowerString() === 'class'
            && $expr->class instanceof Name
        ) {
            $className = $this->resolveClassLikeName($expr->class);

            if ($className !== null) {
                return $className;
            }
        }

        if ($expr instanceof NamespaceMagicConst) {
            return $this->namespaceAnalysis->name;
        }

        throw new ConstExprEvaluationException('Expression is not a resolvable class name.');
    }

    /**
     * Collect the value of a concatenation as the string literal spelling it
     * would be: `'App\\' . 'Service'` and `__NAMESPACE__ . '\Service'` both
     * reference App\Service, never the name a fragment spells on its own.
     *
     * A concatenation that depends on a runtime value has no value to
     * collect. Its literal operands, and the nested concatenations that did
     * resolve, are then collected on their own.
     */
    private function collectConcatReference(Concat $concat): void
    {
        if ($concat->hasAttribute(self::FUNCTION_EXISTS_CHECK_ATTRIBUTE)) {
            return;
        }

        $left  = $this->resolveConcatOperand($concat->left);
        $right = $left === null ? null : $this->resolveConcatOperand($concat->right);

        if ($left !== null && $right !== null) {
            if ($concat->hasAttribute(self::CONCAT_OPERAND_ATTRIBUTE)) {
                $concat->setAttribute(self::CONCAT_VALUE_ATTRIBUTE, $left . $right);
            } else {
                $this->collectStringReference($left . $right);
            }

            return;
        }

        foreach ([$concat->left, $concat->right] as $operand) {
            $value = $operand instanceof String_
                ? $operand->value
                : $operand->getAttribute(self::CONCAT_VALUE_ATTRIBUTE);

            if (is_string($value)) {
                $this->collectStringReference($value);
            }
        }
    }

    /**
     * The string an operand of a concatenation spells: a literal,
     * `__NAMESPACE__`, a nested concatenation, or `X::class`. Null for
     * anything else.
     */
    private function resolveConcatOperand(Expr $expr): ?string
    {
        if ($expr instanceof String_) {
            return $expr->value;
        }

        if ($expr instanceof NamespaceMagicConst) {
            return $this->namespaceAnalysis->name;
        }

        // A nested concatenation is left before the outer one, which finds
        // its value here.
        if ($expr instanceof Concat) {
            $value = $expr->getAttribute(self::CONCAT_VALUE_ATTRIBUTE);

            return is_string($value) ? $value : null;
        }

        // Most other operands are runtime values, which the evaluator can
        // only reject by throwing, so it is asked for class constants only.
        return $expr instanceof ClassConstFetch ? $this->resolveClassNameExpr($expr) : null;
    }

    /**
     * Record a class-name-shaped string as a file reference: the class-like
     * it names, and the function, as it can also be invoked as a callable.
     */
    private function collectStringReference(string $value): void
    {
        // A leading `\` is a valid fully-qualified spelling
        // (`'\App\Contract'`); strip it so the stored name matches the
        // ClassNode::$className form used for usage lookups.
        $value = $this->stripLeadingNamespaceSeparator($value);

        $separatorPosition = strpos($value, '::');

        // A static callable string ('App\Handler::run') references its class
        // only: the method name is neither a class nor a function. A method
        // part that is not an identifier ('App\A::', 'App\A::123',
        // 'App\A::B::run') is not a callable.
        if ($separatorPosition !== false) {
            $staticCallableClass = substr($value, 0, $separatorPosition);

            if (
                preg_match(self::METHOD_NAME_PATTERN, substr($value, $separatorPosition + 2)) === 1
                && preg_match(self::CLASS_LIKE_STRING_PATTERN, $staticCallableClass) === 1
            ) {
                $this->fileReferenceAnalysis->references[$staticCallableClass] = true;
            }

            return;
        }

        if (
            preg_match(self::CLASS_LIKE_STRING_PATTERN, $value) === 1
            && ! isset(self::KEYWORD_CONSTANTS[strtolower($value)])
        ) {
            $this->fileReferenceAnalysis->references[self::STRING_REFERENCE_PREFIX . $value] = true;
        }
    }

    /**
     * `'\App\X'` and `'App\X'` name the same class; the collector stores the
     * latter form so usage keys line up with ClassNode::$className.
     */
    private function stripLeadingNamespaceSeparator(string $name): string
    {
        return str_starts_with($name, '\\') ? substr($name, 1) : $name;
    }

    /**
     * The class-like names in the types of the node's own docblock are
     * dependencies of the active class-like scopes, like the names its code
     * spells; a relative name resolves against the namespace and its imports.
     * Only called for a class-like and its members, with the owning scope
     * already active; the docblock is not kept.
     */
    private function collectDocblockDependencies(SimplePhpDocParser $simplePhpDocParser, Node $node): void
    {
        $docComment = $node->getDocComment();

        if (! $docComment instanceof Doc) {
            return;
        }

        $docblock = $docComment->getText();
        /** @var ClassLikeAnalysis $classLikeAnalysis the owning scope is active */
        $classLikeAnalysis = $this->activeClassLikeAnalyses[count($this->activeClassLikeAnalyses) - 1];

        if ($node instanceof ClassLike) {
            $classLikeAnalysis->docblockLocalTypes = $simplePhpDocParser->extractLocalTypes($docblock);
        }

        $classNames = $simplePhpDocParser->extractClassNames(
            $docblock,
            $this->namespaceAnalysis->name,
            $this->namespaceAnalysis->classAliases,
            $classLikeAnalysis->docblockLocalTypes,
        );

        foreach ($classNames as $className) {
            $this->addDependency($className, true);
        }
    }

    private function addDependency(string $dependency, bool $isClassName): void
    {
        // Existing entries need no write: this keeps shared dependency sets
        // (including namespace imports) from being copied just to store true again.
        foreach ($this->activeClassLikeAnalyses as $activeClassLikeAnalysis) {
            $activeClassLikeAnalysis->dependencies[$dependency] ??= true;

            if ($isClassName) {
                $activeClassLikeAnalysis->classDependencies[$dependency] ??= true;
            }
        }

        $activeFunctionLikeCount = count($this->activeFunctionLikeAnalyses);

        if ($activeFunctionLikeCount > 0) {
            $activeFunctionLikeAnalysis = $this->activeFunctionLikeAnalyses[$activeFunctionLikeCount - 1];

            $activeFunctionLikeAnalysis->dependencies[$dependency] ??= true;

            if ($isClassName) {
                $activeFunctionLikeAnalysis->classDependencies[$dependency] ??= true;
            }
        }
    }

    private function addFunctionCallName(Name $functionCallName): void
    {
        foreach ($this->activeClassLikeAnalyses as $activeClassLikeAnalysis) {
            $activeClassLikeAnalysis->functionCallNames[] = $functionCallName;
        }

        $activeFunctionLikeCount = count($this->activeFunctionLikeAnalyses);

        if ($activeFunctionLikeCount > 0) {
            $this->activeFunctionLikeAnalyses[$activeFunctionLikeCount - 1]->functionCallNames[] = $functionCallName;
        }
    }

    private function addSuperglobal(string $superglobal): void
    {
        foreach ($this->activeClassLikeAnalyses as $activeClassLikeAnalysis) {
            $activeClassLikeAnalysis->superglobals[$superglobal] = true;
        }

        $activeFunctionLikeCount = count($this->activeFunctionLikeAnalyses);

        if ($activeFunctionLikeCount > 0) {
            $this->activeFunctionLikeAnalyses[$activeFunctionLikeCount - 1]->superglobals[$superglobal] = true;
        }
    }

    /**
     * `$this` belongs to every anonymous function entered since the innermost
     * class-like, as a non-static anonymous function captures it from its
     * enclosing scope through any number of nested non-static anonymous
     * functions.
     */
    private function markThisUsage(): void
    {
        $depth = $this->declaringClassLikeAnalysis()->functionLikeDepthAtEntry ?? 0;

        for ($index = count($this->activeFunctionLikeAnalyses) - 1; $index >= $depth; $index--) {
            $this->activeFunctionLikeAnalyses[$index]->usesThis = true;
        }
    }

    /**
     * `self::method()`, `static::method()`, and a call through the enclosing
     * class's own name need `$this` when the current class-like declares a
     * non-static method. Only local declarations are inspected; unresolved
     * methods retain the assumption that they are static. The method lookup
     * runs first, so the class name is only compared for a call that names
     * a locally declared non-static method.
     *
     * `parent::method()` forwards `$this` to a non-static parent method. The
     * parent class may live in another file, so only a call to the method
     * the enclosing method overrides is decided here: an override is static
     * exactly when the method it overrides is, so inside a non-static method
     * such a call counts as `$this` usage.
     */
    private function collectImplicitThisMethodCall(StaticCall $staticCall): void
    {
        if (! $staticCall->class instanceof Name || ! $staticCall->name instanceof Identifier) {
            return;
        }

        $className  = $staticCall->class->toLowerString();
        $methodName = $staticCall->name->toLowerString();

        if ($className === 'parent') {
            if ($this->activeMethodAnalyses === []) {
                return;
            }

            $methodAnalysis = end($this->activeMethodAnalyses);

            if (! $methodAnalysis->isStatic && $methodName === $methodAnalysis->name) {
                $this->markThisUsage();
            }

            return;
        }

        $classLikeAnalysis = $this->declaringClassLikeAnalysis();

        if (($classLikeAnalysis?->methodStaticFlags[$methodName] ?? null) !== false) {
            return;
        }

        if (
            $className === 'self'
            || $className === 'static'
            || ($classLikeAnalysis->name !== null && $className === strtolower($classLikeAnalysis->name))
        ) {
            $this->markThisUsage();
        }
    }

    private function addLanguageConstruct(string $languageConstruct): void
    {
        foreach ($this->activeClassLikeAnalyses as $activeClassLikeAnalysis) {
            $activeClassLikeAnalysis->languageConstructs[$languageConstruct] = true;
        }

        $activeFunctionLikeCount = count($this->activeFunctionLikeAnalyses);

        if ($activeFunctionLikeCount > 0) {
            $this->activeFunctionLikeAnalyses[$activeFunctionLikeCount - 1]
                ->languageConstructs[$languageConstruct] = true;
        }
    }

    private function collectClassLike(ClassLike $classLike, ClassLikeAnalysis $classLikeAnalysis): void
    {
        /** @var string $className a named class-like: anonymous classes go to collectAnonymousClass() */
        $className            = $classLikeAnalysis->name;
        $analysis             = $this->collectClassLikeAnalysis($classLikeAnalysis);
        [$layer, $layers]     = $this->resolveLayerData($className);
        $implements           = $this->collectImplements($classLike);
        $interfaceExtends     = $this->collectInterfaceExtends($classLike);
        [$isApi, $isInternal] = $this->detectDocBlockTags($classLike);

        $this->classNodes[] = new ClassNode(
            className:          $className,
            file:               $this->fileSyntaxAnalysis->file,
            line:               $classLike->getStartLine(),
            layer:              $layer,
            extends:            $classLikeAnalysis->parent,
            isAbstract:        $classLike instanceof Class_ && $classLike->isAbstract(),
            isFinal:            $classLike instanceof Class_ && $classLike->isFinal(),
            isInterface:        $classLikeAnalysis->isInterface,
            isReadonly:         $classLike instanceof Class_ && $classLike->isReadonly(),
            isTrait:            $classLike instanceof Trait_,
            dependencies:       $analysis['dependencies'],
            implements:         $implements,
            traits:             $analysis['traits'],
            methods:            $analysis['methods'],
            constants:          $analysis['constants'],
            properties:         $analysis['properties'],
            functionCalls:      $analysis['functionCalls'],
            superglobals:       $analysis['superglobals'],
            languageConstructs: $analysis['languageConstructs'],
            layers:             $layers,
            isEnum:             $classLike instanceof Enum_,
            interfaceExtends:   $interfaceExtends,
            enumCases:          $analysis['enumCases'],
            enumBackingType:    $classLike instanceof Enum_ && $classLike->scalarType instanceof Identifier
                                    ? $classLike->scalarType->toLowerString()
                                    : null,
            nonClassDependencies: $analysis['nonClassDependencies'],
            constantFetches:    $analysis['constantFetches'],
            isApi:              $isApi,
            isInternal:         $isInternal,
            signatures:         $analysis['signatures'],
            attributes:         $this->collectAttributes($classLike),
        );
    }

    private function collectAnonymousClass(
        Class_ $class,
        ClassLikeAnalysis $classLikeAnalysis,
        ?string $enclosingClassName,
        ?string $enclosingFunctionName,
    ): void {
        $analysis         = $this->collectClassLikeAnalysis($classLikeAnalysis);
        [$layer, $layers] = $this->resolveLayerData($enclosingClassName ?? $enclosingFunctionName ?? '');

        $this->anonymousClassNodes[] = new AnonymousClassNode(
            file:                  $this->fileSyntaxAnalysis->file,
            line:                  $class->getStartLine(),
            extends:               $classLikeAnalysis->parent,
            implements:            $this->collectImplements($class),
            traits:                $analysis['traits'],
            layer:                 $layer,
            enclosingClassName:    $enclosingClassName,
            enclosingFunctionName: $enclosingFunctionName,
            hasEmptyParentheses:   AnonymousClassParentheses::emptyTokenRange(
                $this->fileSyntaxAnalysis->tokens,
                $class,
            ) !== null,
            layers:                $layers,
            isReadonly:            $class->isReadonly(),
            dependencies:          $analysis['dependencies'],
            methods:               $analysis['methods'],
            constants:             $analysis['constants'],
            properties:            $analysis['properties'],
            functionCalls:         $analysis['functionCalls'],
            superglobals:          $analysis['superglobals'],
            languageConstructs:    $analysis['languageConstructs'],
            nonClassDependencies:  $analysis['nonClassDependencies'],
            attributes: $this->collectAttributes($class),
        );
    }

    private function collectFunctionLike(FunctionLikeAnalysis $functionLikeAnalysis): void
    {
        $functionLike  = $functionLikeAnalysis->functionLike;
        $functionCalls = $this->collectFunctionCalls(
            $functionLikeAnalysis->functionCallNames,
            $functionLikeAnalysis->dependencies,
        );

        $dependencies       = array_keys($functionLikeAnalysis->dependencies);
        $functionCalls      = array_keys($functionCalls);
        $superglobals       = array_keys($functionLikeAnalysis->superglobals);
        $languageConstructs = array_keys($functionLikeAnalysis->languageConstructs);
        $hasReturnType      = $functionLike->getReturnType() instanceof Node;
        $paramCount         = count($functionLike->getParams());
        $lineCount          = $this->calculateLineCount($functionLike);

        if ($functionLike instanceof Function_) {
            /** @var string $functionName */
            $functionName     = $functionLikeAnalysis->enclosingFunctionName;
            [$layer, $layers] = $this->resolveLayerData($functionName);

            // As for a class-like: class names are case-insensitive, and a
            // name also used as a class-like name is that class-like.
            $classDependencyMap = array_change_key_case($functionLikeAnalysis->classDependencies);
            $classDependencies  = [];

            foreach ($classDependencyMap === [] ? [] : $dependencies as $dependency) {
                if (isset($classDependencyMap[strtolower($dependency)])) {
                    $classDependencies[] = $dependency;
                }
            }

            $this->functionNodes[] = new FunctionNode(
                functionName:         $functionName,
                file:                 $this->fileSyntaxAnalysis->file,
                line:                 $functionLike->getStartLine(),
                layer:                $layer,
                hasReturnType:        $hasReturnType,
                paramCount:           $paramCount,
                cyclomaticComplexity: $functionLikeAnalysis->cyclomaticComplexity,
                lineCount:            $lineCount,
                dependencies:         $dependencies,
                functionCalls:        $functionCalls,
                superglobals:         $superglobals,
                languageConstructs:   $languageConstructs,
                layers:               $layers,
                isConditional: ! isset($this->fileReferenceAnalysis->declaredFunctions[strtolower($functionName)]),
                attributes: $this->collectAttributes($functionLike),
                nestingDepth:         $functionLikeAnalysis->nestingDepth,
                classDependencies:    $classDependencies,
            );

            return;
        }

        // The layer of an anonymous function is resolved by its file and, for
        // name pattern layers, by the named scope declaring it.
        $scopeName        = $functionLikeAnalysis->enclosingClassName
            ?? $functionLikeAnalysis->enclosingFunctionName
            ?? '';
        [$layer, $layers] = $this->resolveLayerData($scopeName);

        $this->anonymousFunctionNodes[] = new AnonymousFunctionNode(
            file:                  $this->fileSyntaxAnalysis->file,
            line:                  $functionLike->getStartLine(),
            layer:                 $layer,
            isArrowFunction:       $functionLike instanceof ArrowFunction,
            isStatic:              $functionLike->static,
            enclosingClassName:    $functionLikeAnalysis->enclosingClassName,
            enclosingFunctionName: $functionLikeAnalysis->enclosingFunctionName,
            usesThis:              $functionLikeAnalysis->usesThis,
            hasReturnType:         $hasReturnType,
            paramCount:            $paramCount,
            cyclomaticComplexity:  $functionLikeAnalysis->cyclomaticComplexity,
            lineCount:             $lineCount,
            dependencies:          $dependencies,
            functionCalls:         $functionCalls,
            superglobals:          $superglobals,
            languageConstructs:    $languageConstructs,
            layers:                $layers,
            requiresObjectBinding: $functionLikeAnalysis->requiresObjectBinding,
            attributes: $this->collectAttributes($functionLike),
            nestingDepth:          $functionLikeAnalysis->nestingDepth,
        );
    }

    /**
     * Resolve both layer representations for a scope. With zero or one match,
     * resolveAll() already determines the primary layer; the separate
     * resolve() pass is only needed for overlapping layer matches. Repeated
     * lookups are cached by ChainLayerResolver.
     *
     * @return array{0: string|null, 1: list<string>}
     */
    private function resolveLayerData(string $scopeName): array
    {
        $layers = $this->layerResolver->resolveAll($scopeName, $this->fileSyntaxAnalysis->file);
        $layer  = match (count($layers)) {
            0       => null,
            1       => $layers[0],
            default => $this->layerResolver->resolve($scopeName, $this->fileSyntaxAnalysis->file),
        };

        return [$layer, $layers];
    }

    private function resolveFunctionDeclarationName(Function_ $function): string
    {
        return isset($function->namespacedName)
            ? $function->namespacedName->toString()
            : (string) $function->name;
    }

    private function resolveClassName(ClassLike $classLike): string
    {
        return isset($classLike->namespacedName)
            ? $classLike->namespacedName->toString()
            : (string) $classLike->name;
    }

    /**
     * Whether the docblock carries the `@api` and `@internal` tags.
     *
     * @return array{bool, bool} [isApi, isInternal]
     */
    private function detectDocBlockTags(ClassLike $classLike): array
    {
        $docComment = $classLike->getDocComment();

        if (! $docComment instanceof Doc) {
            return [false, false];
        }

        $text = $docComment->getText();

        return [
            preg_match(sprintf(self::DOC_BLOCK_TAG_PATTERN, 'api'), $text) === 1,
            preg_match(sprintf(self::DOC_BLOCK_TAG_PATTERN, 'internal'), $text) === 1,
        ];
    }

    /**
     * @return array{
     *     dependencies: list<string>,
     *     nonClassDependencies: list<string>,
     *     constantFetches: list<string>,
     *     signatures: list<ClassSignature>,
     *     functionCalls: list<string>,
     *     superglobals: list<string>,
     *     languageConstructs: list<string>,
     *     traits: list<string>,
     *     constants: ConstantNode[],
     *     properties: PropertyNode[],
     *     methods: MethodNode[],
     *     enumCases: EnumCaseNode[]
     * }
     */
    private function collectClassLikeAnalysis(ClassLikeAnalysis $classLikeAnalysis): array
    {
        $functionCalls = $this->collectFunctionCalls(
            $classLikeAnalysis->functionCallNames,
            $classLikeAnalysis->dependencies,
        );

        // Class names are case-insensitive. A normalized set avoids sorting
        // both dependency arrays and invoking a comparator for each match.
        $classDependencies    = array_change_key_case($classLikeAnalysis->classDependencies);
        $nonClassDependencies = [];

        foreach ($classLikeAnalysis->dependencies as $dependency => $isDependency) {
            if (! isset($classDependencies[strtolower($dependency)])) {
                $nonClassDependencies[] = $dependency;
            }
        }

        return [
            'dependencies'         => array_keys($classLikeAnalysis->dependencies),
            'nonClassDependencies' => $nonClassDependencies,
            'constantFetches'      => array_keys($classLikeAnalysis->constantFetches),
            'signatures'           => $classLikeAnalysis->signatures,
            'functionCalls'        => array_keys($functionCalls),
            'superglobals'         => array_keys($classLikeAnalysis->superglobals),
            'languageConstructs'   => array_keys($classLikeAnalysis->languageConstructs),
            'traits'               => $classLikeAnalysis->traits,
            'constants'            => $classLikeAnalysis->constants,
            'properties'           => $classLikeAnalysis->properties,
            'methods'              => $classLikeAnalysis->methods,
            'enumCases'            => $classLikeAnalysis->enumCases,
        ];
    }

    /**
     * @param list<Name> $names
     * @param array<string, true> $dependencies
     * @return array<string, true>
     */
    private function collectFunctionCalls(array $names, array &$dependencies): array
    {
        $calls = [];

        foreach ($names as $name) {
            $functionName         = $this->resolveFunctionName($name);
            $calls[$functionName] = true;

            // Same-file declarations resolve without a runtime fallback. Keep
            // their dependencies consistent with fully qualified calls, while
            // leaving unresolved calls and class references unchanged.
            if (isset($this->fileReferenceAnalysis->declaredFunctions[strtolower($functionName)])) {
                $dependencies[$functionName] = true;
            }
        }

        return $calls;
    }

    /**
     * Whether the callee is function_exists() with its name left open, as in
     * `function_exists(?)`, `function_exists(function: ?)`, or
     * `function_exists(...)`: the value it is then invoked or piped with is
     * only probed. Asked on entering the invocation or the pipe, which is
     * before the NameResolver reaches the callee, so an unqualified name is
     * resolved through the function imports here.
     */
    private function isOpenFunctionExistsCheck(Expr $callee): bool
    {
        if (
            ! $callee instanceof FuncCall
            || ! $callee->name instanceof Name
            || ! $callee->isPartialFunctionApplication()
            || $callee->getArg('function', 0) instanceof Arg
        ) {
            return false;
        }

        $name = $callee->name;

        if ($name instanceof FullyQualified) {
            return $name->toLowerString() === 'function_exists';
        }

        if (! $name->isUnqualified()) {
            return false;
        }

        // Without an import, a name in a namespace may be a namespaced
        // function that calls the value it is given: PHP falls back to the
        // global function only when none exists, which is not known here, so
        // the value stays a reference.
        $alias        = $name->toLowerString();
        $functionName = $this->namespaceAnalysis->functionAliases[$alias]
            ?? ($this->namespaceAnalysis->name === '' ? $alias : '');

        return strcasecmp($functionName, 'function_exists') === 0;
    }

    private function resolveFunctionName(Name $name): string
    {
        $functionName = $name->toString();

        if ($name instanceof FullyQualified) {
            // Only read back for the file references, see afterTraverse().
            if ($this->withFileReferences && ! str_contains($functionName, '\\')) {
                $this->fileReferenceAnalysis->globalFunctionCalls[$name->toLowerString()] = $functionName;
            }

            return $functionName;
        }

        $namespacedName = $name->getAttribute('namespacedName');

        if ($namespacedName instanceof Name) {
            $namespacedNameString = $namespacedName->toString();

            // A call may be collected by its closure and enclosing scopes,
            // and repeated throughout the file. Resolve each spelling once.
            if (isset($this->fileReferenceAnalysis->resolvedFunctionNames[$namespacedNameString])) {
                return $this->fileReferenceAnalysis->resolvedFunctionNames[$namespacedNameString];
            }

            if (isset($this->fileReferenceAnalysis->declaredFunctions[strtolower($namespacedNameString)])) {
                return $this->fileReferenceAnalysis->resolvedFunctionNames[$namespacedNameString]
                    = $namespacedNameString;
            }

            // Declared in another file or not at all: which function PHP
            // calls is resolved once every function is known. The marker is
            // recorded on the calling scope only, not as a file reference: a
            // file reference has no caller, so a self-call could not be told
            // apart, and a conditionally declared function calling only
            // itself must stay unused.
            if ($this->withFileReferences) {
                $this->fileReferenceAnalysis->fallbackNames[$name->toLowerString()] = true;
            }

            $functionName = $this->fileReferenceAnalysis->resolvedFunctionNames[$namespacedNameString]
                = self::FUNCTION_FALLBACK_MARKER_PREFIX . $namespacedNameString;
        }

        return $functionName;
    }

    private function addFunctionFallback(Name $name, Name $namespacedName): void
    {
        $reference = self::FUNCTION_FALLBACK_MARKER_PREFIX . $namespacedName->toString();

        $this->fileReferenceAnalysis->references[$reference]                = true;
        $this->fileReferenceAnalysis->fallbackNames[$name->toLowerString()] = true;
    }

    /**
     * @return list<string>
     */
    private function collectImplements(ClassLike $classLike): array
    {
        $interfaces = [];

        if ($classLike instanceof Class_ || $classLike instanceof Enum_) {
            foreach ($classLike->implements as $interface) {
                $interfaces[] = $interface->toString();
            }
        }

        return $interfaces;
    }

    /**
     * The attributes on the declaration, with names resolved by the NameResolver.
     *
     * @return list<string>
     */
    private function collectAttributes(ClassLike|Function_|Closure|ArrowFunction $classLike): array
    {
        $attributes = [];

        foreach ($classLike->attrGroups as $attrGroup) {
            foreach ($attrGroup->attrs as $attr) {
                $attributes[] = $attr->name->toString();
            }
        }

        return $attributes;
    }

    /**
     * @return list<string>
     */
    private function collectInterfaceExtends(ClassLike $classLike): array
    {
        if (! $classLike instanceof Interface_) {
            return [];
        }

        $parents = [];

        foreach ($classLike->extends as $parent) {
            $parents[] = $parent->toString();
        }

        return $parents;
    }

    private function resolveVisibilityName(ClassMethod|ClassConst|Property|Param $node): string
    {
        if ($node->isProtected()) {
            return 'protected';
        }

        if ($node->isPrivate()) {
            return 'private';
        }

        return 'public';
    }

    /**
     * Lines spanned by the body statements. An arrow function's body is its
     * single expression, which php-parser exposes as one return statement.
     */
    private function calculateLineCount(FunctionLike $functionLike): int
    {
        $stmts = $functionLike->getStmts();

        if ($stmts === null || $stmts === []) {
            return 0;
        }

        $lastIndex = count($stmts) - 1;
        return $stmts[$lastIndex]->getEndLine() - $stmts[0]->getStartLine() + 1;
    }
}
