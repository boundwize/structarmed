<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\PhpDoc;

use function array_keys;
use function min;
use function preg_match;
use function preg_match_all;
use function str_contains;
use function str_ends_with;
use function strcspn;
use function strlen;
use function strpos;
use function strspn;
use function substr;

use const PREG_OFFSET_CAPTURE;

/**
 * Finds the explicitly fully qualified class-like names (`\App\Entity\User`)
 * in the type declarations of a docblock. It is a dependency scanner, not a
 * PHPDoc parser: a type is only walked far enough to tell where it ends and
 * which names sit in a type position, and nothing is resolved or validated.
 *
 * An annotation whose type cannot be delimited safely contributes nothing:
 * a missed dependency is preferred over one made up from prose.
 *
 * @internal
 */
final class SimplePhpDocParser
{
    /**
     * The annotations whose value starts with a type. Anything else, including
     * every other `@phpstan-*` and `@psalm-*` annotation, is not read.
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
     * An annotation at the start of a docblock line. The name also takes `\`,
     * so an annotation class (`@ORM\Column`) ends the annotation before it.
     */
    private const TAG_PATTERN = '~^[ \t]*+(?:/\*\*|\*)?+[ \t]*+@[A-Za-z0-9_\\\\-]++~m';

    /** A fully qualified name at the scan position. */
    private const NAME_PATTERN =
        '~\G(?:\\\\[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*+)++~';

    /**
     * Any other operand at the scan position: a keyword or relative name, a
     * number, a variable, `...`, `*`, or the `=` of an optional parameter.
     */
    private const WORD_PATTERN = '~\G[A-Za-z0-9_\x80-\xff\\\\$.*=+-]++~';

    private const CLOSERS = [
        '<' => '>',
        '(' => ')',
        '{' => '}',
        '[' => ']',
    ];

    /**
     * @return list<string> Without the leading `\`, spelled as written, each once
     */
    public function extractClassNames(string $docblock): array
    {
        if (! str_contains($docblock, '\\')) {
            return [];
        }

        if (! preg_match_all(self::TAG_PATTERN, $docblock, $tags, PREG_OFFSET_CAPTURE)) {
            return [];
        }

        $end   = str_ends_with($docblock, '*/') ? strlen($docblock) - 2 : strlen($docblock);
        $names = [];
        // The next `\` at or after the annotation read last: searched again
        // only once an annotation starts past it, so the docblock is searched once.
        $separator = 0;

        // Keep only each full tag and its offset; capturing the name separately
        // would allocate another pair of values for every annotation.
        foreach ($tags[0] as $index => [$tag, $tagOffset]) {
            $tagName = substr($tag, strpos($tag, '@') + 1);

            if (! isset(self::TYPE_TAGS[$tagName])) {
                continue;
            }

            $start = $tagOffset + strlen($tag);

            if ($separator < $start) {
                $separator = strpos($docblock, '\\', $start);

                if ($separator === false) {
                    break;
                }
            }

            // The annotation ends where the next one starts.
            $limit = $tags[0][$index + 1][1] ?? $end;

            if ($separator < $limit && strspn($docblock, " \t\r\n", $start, 1) === 1) {
                /** @disregard P1006 offsets are int under PREG_OFFSET_CAPTURE */
                $names += $this->scanType($docblock, $start, $limit);
            }
        }

        return array_keys($names);
    }

    /**
     * Walks one type from $position, keeping only the delimiter nesting and
     * whether an operand is due. At the top level the type ends at the first
     * whitespace not followed by `|` or `&`: the rest is the variable name or
     * the description. Inside delimiters everything up to the closing one is
     * type, and has to read as one: an operator left without its operand, or
     * two types side by side, drops the annotation.
     *
     * @return array<string, true> Empty unless the type ends complete and balanced
     */
    private function scanType(string $docblock, int $position, int $limit): array
    {
        $names          = [];
        $closers        = '';
        $expectsOperand = true;
        // An operator waits for its operand: unlike after an opening
        // delimiter or a comma, a closing delimiter cannot come next.
        $requiresOperand = false;
        // The name read last, while it can still turn out to be a shape key.
        $keyCandidate = null;

        while (true) {
            $next = $this->skipWhitespace($docblock, $position, $limit);

            if ($next >= $limit) {
                break;
            }

            $char = $docblock[$next];

            if ($next !== $position && $closers === '' && ! $expectsOperand && $char !== '|' && $char !== '&') {
                break;
            }

            $position = $next;

            switch ($char) {
                case '&':
                    // `@param \App\User &$user` and `&...$users` pass by reference.
                    $operand = $this->skipWhitespace($docblock, $position + 1, $limit);

                    if ($closers === '' && strspn($docblock, '$.', $operand, 1) === 1) {
                        break 2;
                    }

                    // no break
                case '|':
                case ',':
                    if ($char === ',' && $closers === '') {
                        break 2;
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
                    $closers        .= self::CLOSERS[$char];
                    $expectsOperand  = true;
                    $requiresOperand = false;
                    $keyCandidate    = null;
                    $position++;

                    continue 2;

                case '>':
                case ')':
                case '}':
                case ']':
                    if ($requiresOperand || substr($closers, -1) !== $char) {
                        return [];
                    }

                    $closers        = substr($closers, 0, -1);
                    $expectsOperand = false;
                    $keyCandidate   = null;
                    $position++;

                    continue 2;

                case '?':
                    // `key?:` keeps the key candidate for the colon; a nullable
                    // or conditional type does not.
                    if (($docblock[$position + 1] ?? '') !== ':') {
                        $keyCandidate = null;
                    }

                    $expectsOperand  = true;
                    $requiresOperand = true;
                    $position++;

                    continue 2;

                case ':':
                    // `\App\Status::ACTIVE`: the constant name follows as a word.
                    if (($docblock[$position + 1] ?? '') === ':') {
                        $expectsOperand  = true;
                        $requiresOperand = true;
                        $keyCandidate    = null;
                        $position       += 2;

                        continue 2;
                    }

                    if ($closers === '') {
                        // Only the return type of a callable continues a top-level type.
                        if ($docblock[$position - 1] !== ')') {
                            break 2;
                        }
                    } elseif ($keyCandidate !== null && str_ends_with($closers, '}')) {
                        unset($names[$keyCandidate]);
                    }

                    $expectsOperand  = true;
                    $requiresOperand = true;
                    $keyCandidate    = null;
                    $position++;

                    continue 2;
            }

            $keyCandidate = null;

            if (! $expectsOperand) {
                // An operand right after a complete top-level type is no part of it.
                if ($closers === '') {
                    break;
                }

                // Inside delimiters a type is only followed by a parameter
                // name (`$user`, `...$users`) or the `is` of a conditional.
                if (preg_match(self::WORD_PATTERN, $docblock, $match, 0, $position) !== 1) {
                    return [];
                }

                if ($match[0] === 'is') {
                    $expectsOperand  = true;
                    $requiresOperand = true;
                } elseif ($match[0][0] !== '$' && $match[0][0] !== '.') {
                    return [];
                }

                $position += strlen($match[0]);

                continue;
            }

            $requiresOperand = false;

            $expectsOperand = false;

            if ($char === '\\') {
                if (preg_match(self::NAME_PATTERN, $docblock, $match, 0, $position) !== 1) {
                    return [];
                }

                $position += strlen($match[0]);

                // `\App\\User` and `\App\Foo-Bar` are not class-like names.
                if (strspn($docblock, '\\-', $position, 1) === 1) {
                    return [];
                }

                $name = substr($match[0], 1);

                if (! isset($names[$name])) {
                    $keyCandidate = $name;
                    $names[$name] = true;
                }

                continue;
            }

            if ($char === "'" || $char === '"') {
                $position = $this->skipQuoted($docblock, $position, $limit, $char);

                if ($position === null) {
                    return [];
                }

                continue;
            }

            if (preg_match(self::WORD_PATTERN, $docblock, $match, 0, $position) !== 1) {
                return [];
            }

            $position = min($position + strlen($match[0]), $limit);

            // `$flag is not \App\User`: the negated type still follows.
            if ($match[0] === 'not') {
                $expectsOperand = true;
            }
        }

        return $closers === '' && ! $expectsOperand ? $names : [];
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
