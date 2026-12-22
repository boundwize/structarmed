<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\Class_;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Rule\RuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function preg_match;
use function sprintf;
use function strtolower;
use function trim;

final readonly class ClassNameMustBeStudlyCapsRule implements RuleInterface
{
    /**
     * Words PHP rejects as a class name: keywords, plus reserved type and class names.
     * `enum` is left out: `Enum` is a valid class name, and so are words holding an underscore (`include_once`),
     * which `IncludeOnce` spells without an escape.
     *
     * Keyed by the lower case word, for a case-insensitive lookup.
     *
     * @var array<string, true>
     */
    private const RESERVED_WORDS = [
        'abstract'   => true,
        'and'        => true,
        'array'      => true,
        'as'         => true,
        'bool'       => true,
        'break'      => true,
        'callable'   => true,
        'case'       => true,
        'catch'      => true,
        'class'      => true,
        'clone'      => true,
        'const'      => true,
        'continue'   => true,
        'declare'    => true,
        'default'    => true,
        'die'        => true,
        'do'         => true,
        'echo'       => true,
        'else'       => true,
        'elseif'     => true,
        'empty'      => true,
        'enddeclare' => true,
        'endfor'     => true,
        'endforeach' => true,
        'endif'      => true,
        'endswitch'  => true,
        'endwhile'   => true,
        'eval'       => true,
        'exit'       => true,
        'extends'    => true,
        'false'      => true,
        'final'      => true,
        'finally'    => true,
        'float'      => true,
        'fn'         => true,
        'for'        => true,
        'foreach'    => true,
        'function'   => true,
        'global'     => true,
        'goto'       => true,
        'if'         => true,
        'implements' => true,
        'include'    => true,
        'instanceof' => true,
        'insteadof'  => true,
        'int'        => true,
        'interface'  => true,
        'isset'      => true,
        'iterable'   => true,
        'list'       => true,
        'match'      => true,
        'mixed'      => true,
        'namespace'  => true,
        'never'      => true,
        'new'        => true,
        'null'       => true,
        'object'     => true,
        'or'         => true,
        'parent'     => true,
        'print'      => true,
        'private'    => true,
        'protected'  => true,
        'public'     => true,
        'readonly'   => true,
        'require'    => true,
        'return'     => true,
        'self'       => true,
        'static'     => true,
        'string'     => true,
        'switch'     => true,
        'throw'      => true,
        'trait'      => true,
        'true'       => true,
        'try'        => true,
        'unset'      => true,
        'use'        => true,
        'var'        => true,
        'void'       => true,
        'while'      => true,
        'xor'        => true,
        'yield'      => true,
    ];

    public function __construct(
        private string $layer
    ) {
    }

    public function appliesTo(ClassNode $classNode): bool
    {
        return $classNode->isInLayer($this->layer);
    }

    public function evaluate(ClassNode $classNode): ?RuleViolation
    {
        $shortName = $classNode->shortName();
        $word      = trim($shortName, '_');

        if (preg_match('/^[A-Z][A-Za-z0-9]*$/', $word) === 1) {
            if ($word === $shortName) {
                return null;
            }

            // a reserved word cannot be a class name, so surrounding underscores are its usual escape: Empty_, _List
            // keywords are case-insensitive, so LIST_ is as much an escape as List_
            if (isset(self::RESERVED_WORDS[strtolower($word)])) {
                return null;
            }
        }

        return new RuleViolation(
            message:   sprintf('%s [%s] must be declared in StudlyCaps', $classNode->getType(), $classNode->className),
            file:      $classNode->file,
            line:      $classNode->line,
            className: $classNode->className,
            layer:     $classNode->layer,
        );
    }
}
