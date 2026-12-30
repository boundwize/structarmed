<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\PhpDoc;

use Closure;

use function array_keys;
use function implode;
use function in_array;
use function min;
use function preg_match;
use function rtrim;
use function sprintf;
use function str_contains;
use function str_ends_with;
use function strcasecmp;
use function strcspn;
use function stripos;
use function strlen;
use function strpos;
use function strspn;
use function strtolower;
use function substr;

use const PREG_OFFSET_CAPTURE;

/**
 * Finds the class-like names in the type declarations of a docblock: the
 * fully qualified ones (`\App\Entity\User`) and the relative ones (`User`,
 * `ORM\Entity`), resolved against the namespace and the imports like a name
 * in code. It is a dependency scanner, not a PHPDoc parser: a type is only
 * walked far enough to tell where it ends and which names sit in a type
 * position, and nothing is validated.
 *
 * An annotation whose type cannot be delimited safely contributes nothing:
 * a missed dependency is preferred over one made up from prose.
 *
 * @internal
 */
final readonly class SimplePhpDocParser
{
    /**
     * The annotations whose value starts with a type. Anything else, including
     * every other `@phpstan-*` and `@psalm-*` annotation, is not read.
     *
     * `@used-by` is left out on purpose: it names the element that uses the
     * documented one, so the dependency runs from that element to this one.
     * Reading it here would reverse the direction, and report a class-like
     * for a dependency it does not have.
     */
    private const TYPE_TAGS = [
        'param'                  => true,
        'return'                 => true,
        'var'                    => true,
        'property'               => true,
        'property-read'          => true,
        'property-write'         => true,
        'mixin'                  => true,
        'throws'                 => true,
        'extends'                => true,
        'implements'             => true,
        'use'                    => true,
        'template-extends'       => true,
        'template-implements'    => true,
        'template-use'           => true,
        'phpstan-param'          => true,
        'phpstan-return'         => true,
        'phpstan-var'            => true,
        'phpstan-property'       => true,
        'phpstan-property-read'  => true,
        'phpstan-property-write' => true,
        'phpstan-throws'         => true,
        'phpstan-extends'        => true,
        'phpstan-implements'     => true,
        'phpstan-use'            => true,
        'psalm-param'            => true,
        'psalm-return'           => true,
        'psalm-var'              => true,
        'psalm-property'         => true,
        'psalm-property-read'    => true,
        'psalm-property-write'   => true,
    ];

    /**
     * The annotations that declare a name local to the docblock, or to the
     * class-like it documents: a template or a type alias, not a class-like.
     */
    private const LOCAL_TYPE_TAGS = [
        'template'                       => true,
        'template-covariant'             => true,
        'template-contravariant'         => true,
        'phpstan-template'               => true,
        'phpstan-template-covariant'     => true,
        'phpstan-template-contravariant' => true,
        'psalm-template'                 => true,
        'psalm-template-covariant'       => true,
        'psalm-template-contravariant'   => true,
        'phpstan-type'                   => true,
        'phpstan-import-type'            => true,
        'psalm-type'                     => true,
        'psalm-import-type'              => true,
    ];

    /**
     * The words of a type that read like a relative name but are none. The
     * hyphenated keywords (`class-string`, `non-empty-list`) need no entry:
     * a name has no hyphen.
     */
    private const KEYWORDS = [
        'int'      => true,
        'string'   => true,
        'bool'     => true,
        'true'     => true,
        'false'    => true,
        'null'     => true,
        'float'    => true,
        'array'    => true,
        'iterable' => true,
        'callable' => true,
        'mixed'    => true,
        'void'     => true,
        'object'   => true,
        'never'    => true,
        'list'     => true,
        'empty'    => true,
        'self'     => true,
        'static'   => true,
        'parent'   => true,
        'new'      => true,
    ];

    /**
     * The words of a type PHP also takes as the name of a class-like. In
     * lowercase (`resource`) each is the type, unless the name is imported;
     * in any other case (`Resource`) it is a relative name.
     */
    private const CLASS_LIKE_KEYWORDS = [
        'integer'  => true,
        'boolean'  => true,
        'double'   => true,
        'resource' => true,
        'noreturn' => true,
        'scalar'   => true,
        'number'   => true,
        'numeric'  => true,
        'not'      => true,
    ];

    /**
     * The words that are a bound in the range of an integer (`int<min, max>`),
     * and a relative name anywhere else: a class-like can be named `Max`.
     */
    private const RANGE_BOUNDS = [
        'min' => true,
        'max' => true,
    ];

    /**
     * An annotation at the start of a docblock line. The name also takes `\`,
     * so an annotation class (`@ORM\Column`) ends the annotation before it.
     * Capture the type too, when possible: a simple type with an optional `?`,
     * or an unspaced union or intersection of them (`User|Admin[]|null`).
     * Any other type still needs scanning.
     *
     * A simple type is a name with optional constant (`Status :: ACTIVE`) and
     * `[]` suffixes. `not` is none: it expects another operand.
     *
     * The union is captured up to 32 simple types, so the work of one match
     * stays far below `pcre.backtrack_limit` whatever the length of the
     * annotation. A longer union is scanned like any other type.
     */
    private const TAG_PATTERN = <<<'REGEX'
        ~
        ^[ \t]*+ (?: /\*\* | \* )?+ [ \t]*+ @ ([A-Za-z0-9_\\-]++) # 1: tag name
        (?:
            [ \t]++ \??
            ( (?&simple) (?: [|&] (?&simple) ){0,31}+ )           # 2: simple types
            (?= [ \t\r\n,] | \*/ | $ )
        )?

        (?(DEFINE)
            (?<simple>
                (?! not (?! [A-Za-z0-9_\x80-\xff\\] ) )
                \\?+ [A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+
                (?: \\ [A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+ )*+
                (?: [ \t]*+ :: [ \t]*+ [A-Za-z0-9_\x80-\xff*]++ )?+
                (?: \[\] )*+
            )
        )
        ~mx
        REGEX;

    /** The characters that end the name of a simple type. */
    private const SIMPLE_NAME_END = " \t:[|&";

    /**
     * A backslash or a possible relative name, excluding the keywords supplied
     * through %s. Prose and literals can match; scanType() checks their context.
     */
    private const CANDIDATE_PATTERN_FORMAT = <<<'REGEX'
        ~
        \\
        |
        (?<! [A-Za-z0-9_\x80-\xff$.*=+-] )
        (?! (?i: %s ) (?! [A-Za-z0-9_\x80-\xff] ) )
        [A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+
        (?! [A-Za-z0-9_\x80-\xff$+-] | \* (?! / ) )
        ~x
        REGEX;

    /**
     * The constant of the name before it, captured with the whitespace around
     * its `::`: `Status::ACTIVE`, `Status :: PREFIX_*`. Read with the name, the
     * constant is never taken for a type, and a name without one costs nothing
     * more: an unmatched last group is left out of the match.
     */
    private const CONSTANT_PATTERN = <<<'REGEX'
        ([ \t]*+::[ \t]*+[A-Za-z0-9_\x80-\xff*]++)?+
        REGEX;

    /** A fully qualified name at the scan position. */
    private const NAME_PATTERN = <<<'REGEX'
        ~\G(?:\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+)++
        REGEX . self::CONSTANT_PATTERN . '~';

    /**
     * Any other operand at the scan position: a keyword or relative name, a
     * number, a variable, `...`, `*`, or the `=` of an optional parameter.
     */
    private const WORD_PATTERN = <<<'REGEX'
        ~\G[A-Za-z0-9_\x80-\xff\\$.*=+-]++
        REGEX . self::CONSTANT_PATTERN . '~';

    /**
     * The same within the templates of a callable, where `=` is a word of
     * its own: the default of `T=User` is a type.
     */
    private const TEMPLATE_WORD_PATTERN = <<<'REGEX'
        ~\G(?:=|[A-Za-z0-9_\x80-\xff\\$.*+-]++)
        REGEX . self::CONSTANT_PATTERN . '~';

    /** A relative name, as the whole of a word. */
    private const RELATIVE_NAME_PATTERN = <<<'REGEX'
        ~^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+(?:\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+)*+$~
        REGEX;

    /** The name a template or type alias declares, and the alias it is imported as. */
    private const LOCAL_TYPE_PATTERN = <<<'REGEX'
        ~
        \G [ \t]++ ([A-Za-z_][A-Za-z0-9_]*+)
        (?:
            [ \t]++ from [ \t]++ [^ \t\r\n]++
            [ \t]++ as [ \t]++ ([A-Za-z_][A-Za-z0-9_]*+)
        )?+
        ~x
        REGEX;

    /**
     * The opening of an HTML tag at the scan position: a `<br>`, `<hr>` or
     * `<wbr>`, which have no closing tag, an element of prose, which is often
     * left open, or a name, then `/>`, an attribute, or `>`. Only that bare
     * `>` is captured, as it alone can still be a generic argument: `<User>`.
     *
     * The elements of prose only match in lowercase: `<P>`, `<B>` and `<I>`
     * can be templates, and any other lowercase name can be a class.
     */
    private const HTML_TAG_PATTERN = <<<'REGEX'
        ~
        \G <
        (?:
            (?: br | hr | wbr ) >
            |
            (?-i: p | b | i | u | em | strong | code | pre | tt | kbd | blockquote
                | ul | ol | li | dl | dt | dd | tr | th | td | h[1-6] ) >
            |
            ([a-z][a-z0-9-]*)                                # 1: name
            (?: [ \t]* /> | [ \t]+ [a-z_:][\w:.-]* [ \t]* = | (>) ) # 2: bare `>`
        )
        ~ix
        REGEX;

    /**
     * The types a signature can follow after whitespace, in lowercase:
     * `Closure (User): Result`. `\Closure` is one too.
     */
    private const CALLABLE_TYPES = [
        'callable'      => true,
        'pure-callable' => true,
        'closure'       => true,
        'pure-closure'  => true,
    ];

    /**
     * The words that lead to the bound or the default of a callable's
     * template: `callable<T of User = Admin>(T): T`.
     */
    private const TEMPLATE_OPERATORS = [
        'of'    => true,
        'as'    => true,
        'super' => true,
        '='     => true,
    ];

    private const CLOSERS = [
        '<' => '>',
        '(' => ')',
        '{' => '}',
        '[' => ']',
    ];

    private string $candidatePattern;

    public function __construct()
    {
        $this->candidatePattern = sprintf(self::CANDIDATE_PATTERN_FORMAT, implode('|', array_keys(self::KEYWORDS)));
    }

    /**
     * @param string                $namespace  The namespace the docblock is in, '' for the global one
     * @param array<string, string> $aliases    The imported names by their lowercase alias
     * @param array<string, true>   $localTypes The templates and type aliases of the documented class-like
     * @return list<string> Fully qualified without the leading `\`, each once
     */
    public function extractClassNames(
        string $docblock,
        string $namespace = '',
        array $aliases = [],
        array $localTypes = [],
    ): array {
        if (preg_match(self::TAG_PATTERN, $docblock, $tag, PREG_OFFSET_CAPTURE) !== 1) {
            return [];
        }

        $candidate = 0;
        $end       = str_ends_with($docblock, '*/') ? strlen($docblock) - 2 : strlen($docblock);
        $names     = [];
        // Only the current tag and its successor are needed, even for a large
        // docblock. The successor delimits types that span multiple lines.
        do {
            $tagName    = $tag[1][0];
            $typeStart  = $tag[1][1] + strlen($tagName);
            $typeEnd    = $tag[0][1] + strlen($tag[0][0]);
            $simpleType = $tag[2][0] ?? null;

            $hasTag = preg_match(self::TAG_PATTERN, $docblock, $tag, PREG_OFFSET_CAPTURE, $typeEnd);

            if (! isset(self::TYPE_TAGS[$tagName])) {
                if (isset(self::LOCAL_TYPE_TAGS[$tagName])) {
                    $localTypes += $this->declaredLocalTypes($docblock, $typeStart);
                }

                continue;
            }

            // Whitespace can also lead to a union or intersection on the
            // next docblock line, to a callable signature or to generic
            // arguments: the type is simple only when none follows.
            $after    = $simpleType === null ? $typeEnd : $this->skipWhitespace($docblock, $typeEnd, $end);
            $isSimple = $simpleType !== null && ! in_array($docblock[$after] ?? '', ['|', '&', '(', '<'], true);

            // A single name, without a constant or `[]` after it.
            if ($isSimple && strcspn($simpleType, self::SIMPLE_NAME_END) === strlen($simpleType)) {
                if (! isset(self::KEYWORDS[strtolower($simpleType)])) {
                    $names[$simpleType] = true;
                }

                continue;
            }

            if ($isSimple) {
                $names += $this->simpleTypeNames($simpleType);

                continue;
            }

            $limit = $hasTag === 1 ? $tag[0][1] : $end;

            // Reuse a later candidate's offset so scalar-only annotations
            // do not repeatedly search the same suffix of the docblock.
            if ($candidate < $typeStart) {
                preg_match($this->candidatePattern, $docblock, $match, PREG_OFFSET_CAPTURE, $typeStart);
                $candidate = $match[0][1] ?? $end;
            }

            if ($candidate < $limit && strspn($docblock, " \t\r\n", $typeStart, 1) === 1) {
                $names += $this->scanType($docblock, $typeStart, $limit);
            }
        } while ($hasTag === 1);

        $classNames = [];

        // A fully qualified name still has its leading `\`, a relative one none.
        foreach ($names as $name => $present) {
            if ($name[0] === '\\') {
                $classNames[substr($name, 1)] = true;

                continue;
            }

            // A template or type alias may be declared after its first use.
            if (isset($localTypes[$name])) {
                continue;
            }

            // `resource` is the type, unless a class-like is imported by that name.
            if (isset(self::CLASS_LIKE_KEYWORDS[$name]) && ! isset($aliases[$name])) {
                continue;
            }

            $classNames[$this->resolve($name, $namespace, $aliases)] = true;
        }

        return array_keys($classNames);
    }

    /**
     * The templates and type aliases a class-like's docblock declares. They
     * are in scope in the docblocks of its members too.
     *
     * @return array<string, true>
     */
    public function extractLocalTypes(string $docblock): array
    {
        if (! str_contains($docblock, 'template') && ! str_contains($docblock, '-type')) {
            return [];
        }

        $localTypes = [];
        $position   = 0;

        while (preg_match(self::TAG_PATTERN, $docblock, $tag, PREG_OFFSET_CAPTURE, $position) === 1) {
            if (isset(self::LOCAL_TYPE_TAGS[$tag[1][0]])) {
                $localTypes += $this->declaredLocalTypes($docblock, $tag[1][1] + strlen($tag[1][0]));
            }

            $position = $tag[0][1] + strlen($tag[0][0]);
        }

        return $localTypes;
    }

    /**
     * The names of an unspaced union or intersection of simple types, each
     * at the start of its type: `User[]|Status::ACTIVE|null`.
     *
     * @return array<string, true>
     */
    private function simpleTypeNames(string $simpleType): array
    {
        $names  = [];
        $length = strlen($simpleType);
        $offset = 0;

        do {
            $nameLength = strcspn($simpleType, self::SIMPLE_NAME_END, $offset);
            $name       = substr($simpleType, $offset, $nameLength);

            if (! isset(self::KEYWORDS[strtolower($name)])) {
                $names[$name] = true;
            }

            // Skip the suffixes of the name, and the operator after them.
            $offset += $nameLength;
            $offset += strcspn($simpleType, '|&', $offset) + 1;
        } while ($offset < $length);

        return $names;
    }

    /** @return array<string, true> */
    private function declaredLocalTypes(string $docblock, int $position): array
    {
        if (preg_match(self::LOCAL_TYPE_PATTERN, $docblock, $match, 0, $position) !== 1) {
            return [];
        }

        // `@phpstan-import-type Row from Table as TableRow` declares `TableRow`.
        return [$match[2] ?? $match[1] => true];
    }

    /**
     * Resolves a relative name like PHP resolves a class name in code: through
     * the import its first segment is the alias of, or against the namespace.
     *
     * @param array<string, string> $aliases
     */
    private function resolve(string $name, string $namespace, array $aliases): string
    {
        $separator = strpos($name, '\\');
        $first     = strtolower($separator === false ? $name : substr($name, 0, $separator));

        if (isset($aliases[$first])) {
            return $separator === false ? $aliases[$first] : $aliases[$first] . substr($name, $separator);
        }

        // `namespace\Entity\User` names the current namespace explicitly.
        if ($first === 'namespace' && $separator !== false) {
            $name = substr($name, $separator + 1);
        }

        return $namespace === '' ? $name : $namespace . '\\' . $name;
    }

    /**
     * Walks one type from $position, keeping only the delimiter nesting and
     * whether an operand is due. At the top level the type ends at the first
     * whitespace not followed by `|`, `&`, or generic arguments: the rest is
     * the variable name or the description. Inside delimiters everything up
     * to the closing one is type, and has to read as one: an operator left
     * without its operand, or two types side by side, drops the annotation.
     *
     * @return array<string, true> Empty unless the type ends complete and balanced;
     *                             a description read as the signature of a callable
     *                             keeps the names before it
     */
    private function scanType(string $docblock, int $position, int $limit): array
    {
        $names = [];
        // Reuse the stack's string buffer: popping only changes the depth,
        // instead of copying the remaining closers into a shorter string.
        $closers        = '';
        $depth          = 0;
        $expectsOperand = true;
        // Mark callable parameter lists at each depth, including nested callables.
        $parameterLists = '';
        // An operator waits for its operand: unlike after an opening
        // delimiter or a comma, a closing delimiter cannot come next.
        $requiresOperand = false;
        // The name read last, while it can still turn out to be a shape key.
        $keyCandidate = null;
        // Where the callable type read last ends, its templates included: its
        // signature may follow whitespace.
        $callableEnd = -1;
        // The nesting depth of the templates of a callable while they are read
        // (`callable<T of User>(T): T`), the names they declare, and the depth
        // of that callable until it ends: the names are local to it.
        $templateDepth = -1;
        $templates     = [];
        $templateScope = -1;
        // Where the `int` read last ends, and the nesting depth of its range
        // while it is read: `min` and `max` are its bounds there.
        $intEnd     = -1;
        $rangeDepth = -1;
        // The first argument of class-string-map declares a template local
        // to the map. Keep each open map's name by its nesting depth.
        $mapEnd       = -1;
        $mapKeyStart  = -1;
        $mapKeyEnd    = -1;
        $mapKeys      = [];
        $mapTemplates = [];
        // The top-level parentheses read last are the signature of a callable.
        $signature = false;
        // A signature after whitespace is one only with its return type:
        // `callable (optional)` is a callable and a description.
        $unreturned = false;
        // The names of the type that was complete before such a signature.
        $complete = [];

        while (true) {
            $next = $position + strspn($docblock, " \t\r", $position, $limit - $position);

            if ($next < $limit && $docblock[$next] === "\n") {
                $next = $this->skipWhitespace($docblock, $next, $limit);
            }

            if ($next >= $limit) {
                break;
            }

            $char = $docblock[$next];

            if ($next !== $position && $depth === 0 && ! $expectsOperand && $char !== '|' && $char !== '&') {
                // `callable (User) : Result`: whitespace may lead to the
                // signature of a callable and to the colon of its return type.
                if ($char === '<') {
                    // `Collection <User>` continues the type, but an HTML
                    // description such as `User <p>Details</p>` does not.
                    if ($this->isHtmlDescription($docblock, $next, $limit)) {
                        break;
                    }
                } elseif ($char === '(' && $position === $callableEnd) {
                    $unreturned = true;
                    $complete   = $names;
                } elseif ($char !== ':' || ! $signature || $docblock[$position - 1] !== ')') {
                    break;
                }
            }

            $operandEnd = $position;
            $position   = $next;

            switch ($char) {
                case '&':
                    // `@param \App\User &$user` and `&...$users` pass by reference.
                    $operand = $this->skipWhitespace($docblock, $position + 1, $limit);

                    if ($depth === 0 && strspn($docblock, '$.', $operand, 1) === 1) {
                        break 2;
                    }

                    // An unnamed callable parameter can end in `&`: it is
                    // passed by reference, not an incomplete intersection.
                    if (
                        ! $expectsOperand
                        && $depth > 0
                        && $parameterLists[$depth - 1] === '1'
                        && strspn($docblock, ',)', $operand, 1) === 1
                    ) {
                        $keyCandidate = null;
                        $position++;

                        continue 2;
                    }

                    // no break
                case '|':
                case ',':
                    if ($char === ',' && $requiresOperand) {
                        return $complete;
                    }

                    if ($char === ',' && $depth === 0) {
                        break 2;
                    }

                    // The callable ends, and the scope of its templates with it.
                    if ($depth === $templateScope) {
                        $templates     = [];
                        $templateScope = -1;
                    }

                    $expectsOperand  = true;
                    $requiresOperand = $char !== ',';
                    $keyCandidate    = null;
                    $position++;

                    continue 2;

                case '<':
                case '(':
                case '{':
                case '[':
                    if ($depth === 0) {
                        $signature = ! $expectsOperand;
                    }

                    $closers[$depth]        = self::CLOSERS[$char];
                    $parameterLists[$depth] = $char === '(' && $operandEnd === $callableEnd ? '1' : '0';
                    $depth++;

                    if ($char === '<' && $operandEnd === $callableEnd) {
                        // A callable within a templated one is not followed:
                        // the scopes of their templates would nest.
                        if ($templateScope !== -1) {
                            return $complete;
                        }

                        $templateDepth = $depth;
                        $templateScope = $templateDepth - 1;
                    }

                    if ($char === '<' && $operandEnd === $intEnd) {
                        $rangeDepth = $depth;
                    } elseif ($char === '<' && $operandEnd === $mapEnd) {
                        $mapKeyStart = $position + 1;
                    }

                    $expectsOperand  = true;
                    $requiresOperand = false;
                    $keyCandidate    = null;
                    $position++;

                    continue 2;

                case '>':
                case ')':
                case '}':
                case ']':
                    if ($requiresOperand || $depth === 0 || $closers[$depth - 1] !== $char) {
                        return $complete;
                    }

                    if (isset($mapKeys[$depth])) {
                        unset($mapTemplates[$mapKeys[$depth]], $mapKeys[$depth]);
                    }

                    $depth--;
                    $expectsOperand = false;
                    $keyCandidate   = null;
                    $position++;

                    if ($depth < $rangeDepth) {
                        $rangeDepth = -1;
                    }

                    if ($depth < $templateDepth) {
                        // The templates of a callable end: its signature follows.
                        $templateDepth = -1;
                        $callableEnd   = $position;
                    } elseif ($depth < $templateScope) {
                        // The callable ends, and the scope of its templates with it.
                        $templates     = [];
                        $templateScope = -1;
                    }

                    continue 2;

                case '?':
                    // `key?:` and `key? :` keep the key candidate for the colon;
                    // a nullable or conditional type does not.
                    if (
                        $keyCandidate !== null
                        && ($docblock[$this->skipWhitespace($docblock, $position + 1, $limit)] ?? '') !== ':'
                    ) {
                        $keyCandidate = null;
                    }

                    $expectsOperand  = true;
                    $requiresOperand = true;
                    $position++;

                    continue 2;

                case ':':
                    // A constant is read with the name before it. A `::` left
                    // over follows no name, or no constant follows it on its line.
                    if (($docblock[$position + 1] ?? '') === ':') {
                        return $complete;
                    }

                    if ($depth === 0) {
                        // Only the return type of a callable continues a top-level type.
                        if ($docblock[$operandEnd - 1] !== ')') {
                            break 2;
                        }

                        $unreturned = false;
                        $complete   = [];
                    } elseif ($keyCandidate !== null && $closers[$depth - 1] === '}') {
                        unset($names[$keyCandidate]);
                    }

                    $expectsOperand  = true;
                    $requiresOperand = true;
                    $keyCandidate    = null;
                    $position++;

                    continue 2;

                case '/':
                    // A line comment can describe an item inside multiline delimiters:
                    // a shape field, a generic argument, a callable parameter.
                    if ($depth > 0 && ($docblock[$position + 1] ?? '') === '/') {
                        $position += strcspn($docblock, "\r\n", $position, $limit - $position);

                        // The key of a class-string-map, or its bound, follows
                        // the comment.
                        if ($operandEnd === $mapKeyStart) {
                            $mapKeyStart = $position;
                        } elseif ($operandEnd === $mapKeyEnd) {
                            $mapKeyEnd = $position;
                        }

                        continue 2;
                    }

                    break;
            }

            $keyCandidate = null;

            if (! $expectsOperand) {
                // An operand right after a complete top-level type is no part of it.
                if ($depth === 0) {
                    break;
                }

                // Inside delimiters a type is only followed by a parameter
                // name (`$user`, `...$users`), the `=` of an optional
                // parameter, the `is` of a conditional, or the bound or
                // default of a template (`T of User`).
                $pattern = $templateDepth === $depth ? self::TEMPLATE_WORD_PATTERN : self::WORD_PATTERN;

                if (preg_match($pattern, $docblock, $match, 0, $position) !== 1) {
                    return $complete;
                }

                $word = $match[0];

                if (
                    $word === 'is'
                    || ($operandEnd === $mapKeyEnd && ($word === 'of' || $word === 'as'))
                    || ($templateDepth === $depth && isset(self::TEMPLATE_OPERATORS[$word]))
                ) {
                    $expectsOperand  = true;
                    $requiresOperand = true;
                } elseif ($word[0] !== '$' && $word[0] !== '.' && $word !== '=') {
                    return $complete;
                }

                $position += strlen($word);

                continue;
            }

            $requiresOperand = false;

            $expectsOperand = false;

            if ($char === '\\') {
                if (preg_match(self::NAME_PATTERN, $docblock, $match, 0, $position) !== 1) {
                    return $complete;
                }

                $name      = $match[0];
                $position += strlen($name);

                if (isset($match[1])) {
                    // `\App\Status::ACTIVE`: the class-like of a constant is no
                    // shape key. `::IN_*` may run into the `*/` of the docblock.
                    $name         = substr($name, 0, -strlen($match[1]));
                    $names[$name] = true;
                    $position     = min($position, $limit);
                } elseif (strspn($docblock, '\\-', $position, 1) === 1) {
                    // `\App\\User` and `\App\Foo-Bar` are not class-like names.
                    return $complete;
                } elseif (! isset($names[$name])) {
                    $keyCandidate = $name;
                    $names[$name] = true;
                }

                if (strcasecmp($name, '\\' . Closure::class) === 0) {
                    $callableEnd = $position;
                }

                continue;
            }

            if ($char === "'" || $char === '"') {
                $position = $this->skipQuoted($docblock, $position, $limit, $char);

                if ($position === null) {
                    return $complete;
                }

                continue;
            }

            $pattern = $templateDepth === $depth ? self::TEMPLATE_WORD_PATTERN : self::WORD_PATTERN;

            if (preg_match($pattern, $docblock, $match, 0, $position) !== 1) {
                return $complete;
            }

            $word   = $match[0];
            $length = strlen($word);

            // `Status::ACTIVE`: the word is the class-like, without its constant.
            if (isset($match[1])) {
                $word = substr($word, 0, -strlen($match[1]));
            }

            // `User|Admin*/`: the `*` of the end of the docblock is no part of the word.
            $word = substr($word, 0, $limit - $position);
            $name = $word;

            // `callable(User=, Admin...)`: an optional and a variadic parameter,
            // the latter also with its name attached (`User...$users`).
            if ($depth !== 0) {
                if (str_ends_with($word, '=')) {
                    $name = substr($word, 0, -1);
                } elseif (str_contains($word, '...')) {
                    $name = substr($word, 0, (int) strpos($word, '...'));
                }
            } elseif (str_ends_with($word, '.')) {
                // `User. See the registry`: the full stop of a sentence ends
                // a top-level type, like it does after `\App\User`.
                $name = rtrim($word, '.');
            }

            // In class-string-map<T of User, Collection<T>>, only User and
            // Collection are dependencies. The bound is optional.
            if ($operandEnd === $mapKeyStart) {
                $mapKeyEnd = $position + $length;
                // A nested map reusing an outer name leaves it in scope.
                if (! isset($mapTemplates[$name])) {
                    $mapKeys[$depth]     = $name;
                    $mapTemplates[$name] = true;
                }
            }

            // `callable<T of User, U>(T): U`: the first name of each template
            // declares it.
            if ($templateDepth === $depth && strspn($docblock, '<,', $operandEnd - 1, 1) === 1) {
                $templates[$name] = true;
            }

            // `$flag is not \App\User`: the negated type still follows. So does
            // the argument after the variance of `Collection<covariant User>`.
            $isModifier = $word === 'not';

            if (($word === 'covariant' || $word === 'contravariant') && $depth > 0 && $closers[$depth - 1] === '>') {
                $after   = $position + strlen($word);
                $operand = $this->skipWhitespace($docblock, $after, $limit);
                // `Collection<covariant >` and `Collection<covariant | User>` name a
                // class-like, like `Collection<covariant>`.
                $isModifier = $operand !== $after && strcspn($docblock, '>,|&[', $operand, 1) === 1;
            }

            if ($isModifier) {
                $expectsOperand = true;
            } elseif (
                ! isset($names[$name])
                && ! isset($templates[$name])
                && ! isset($mapTemplates[$name])
                && ! isset(self::KEYWORDS[strtolower($name)])
                && (
                    $rangeDepth !== $depth
                    || ! isset(self::RANGE_BOUNDS[strtolower($name)])
                    // `int<min, Max::LIMIT>`: the class-like of a constant is no bound.
                    || isset($match[1])
                )
                && preg_match(self::RELATIVE_NAME_PATTERN, $name) === 1
            ) {
                $names[$name] = true;

                // `array{Key::ID: int}`: the class-like of a constant is no shape key.
                if (! isset($match[1])) {
                    $keyCandidate = $name;
                }
            }

            $position = min($position + $length, $limit);

            if (isset(self::CALLABLE_TYPES[strtolower($word)])) {
                $callableEnd = $position;
            } elseif (strcasecmp($word, 'int') === 0) {
                $intEnd = $position;
            } elseif (strcasecmp($word, 'class-string-map') === 0) {
                $mapEnd = $position;
            }
        }

        return $depth === 0 && ! $expectsOperand && ! $unreturned ? $names : $complete;
    }

    private function isHtmlDescription(string $docblock, int $position, int $limit): bool
    {
        if (preg_match(self::HTML_TAG_PATTERN, $docblock, $tag, 0, $position) !== 1) {
            return false;
        }

        $position += strlen($tag[0]);

        // `<br>`, `<p>`, `<br/>` or `<a href=...>`: none can be a generic argument.
        if (! isset($tag[2])) {
            return true;
        }

        // Any other tag is HTML only with its closing tag in the same
        // annotation, in any letter case: `<User>` is a generic argument.
        $annotation = substr($docblock, $position, $limit - $position);
        $closingTag = '</' . $tag[1] . '>';

        return stripos($annotation, $closingTag) !== false;
    }

    /**
     * Whitespace includes the line breaks of a multiline type, each with the
     * `*` gutter of the line it leads to.
     */
    private function skipWhitespace(string $docblock, int $position, int $limit): int
    {
        while (true) {
            $position += strspn($docblock, " \t\r", $position, $limit - $position);

            if ($position >= $limit || $docblock[$position] !== "\n") {
                return $position;
            }

            $position++;
            $position += strspn($docblock, " \t", $position, $limit - $position);

            if ($position < $limit && $docblock[$position] === '*') {
                $position++;
            }
        }
    }

    /**
     * @return int|null The position after the closing quote, null when the
     *                  literal does not end within the annotation
     */
    private function skipQuoted(string $docblock, int $position, int $limit, string $quote): ?int
    {
        $position++;

        while ($position < $limit) {
            $position += strcspn($docblock, $quote . '\\', $position, $limit - $position);

            if ($position < $limit && $docblock[$position] === $quote) {
                return $position + 1;
            }

            // A backslash escapes the character after it.
            $position += 2;
        }

        return null;
    }
}
