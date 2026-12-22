<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\Class_;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Rule\RuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function sprintf;
use function strcasecmp;

final readonly class ClassNameMustBeStudlyCapsRule implements RuleInterface
{
    /**
     * Names a reserved word takes as a class name, spelled as nikic/php-parser names its node classes.
     * PHP rejects each of them without the trailing underscore. `Enum_` is left out: `Enum` is a valid class name.
     *
     * @var list<string>
     */
    private const RESERVED_WORD_NAMES = [
        'Array_',
        'Bool_',
        'Break_',
        'Case_',
        'Catch_',
        'Class_',
        'Clone_',
        'Const_',
        'Continue_',
        'Declare_',
        'Do_',
        'Echo_',
        'Else_',
        'ElseIf_',
        'Empty_',
        'Eval_',
        'Exit_',
        'Finally_',
        'Float_',
        'For_',
        'Foreach_',
        'Function_',
        'Global_',
        'Goto_',
        'If_',
        'Include_',
        'Instanceof_',
        'Int_',
        'Interface_',
        'Isset_',
        'List_',
        'Match_',
        'Namespace_',
        'New_',
        'Object_',
        'Print_',
        'Return_',
        'Static_',
        'String_',
        'Switch_',
        'Throw_',
        'Trait_',
        'Unset_',
        'Use_',
        'Void_',
        'While_',
        'Yield_',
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
        if ($classNode->nameMatches('/^[A-Z][A-Za-z0-9]*$/')) {
            return null;
        }

        $shortName = $classNode->shortName();

        // a reserved word cannot be a class name, so one trailing underscore is its usual escape: Empty_, List_
        // keywords are case-insensitive, so LIST_ is as much an escape as List_
        foreach (self::RESERVED_WORD_NAMES as $reservedWordName) {
            if (strcasecmp($shortName, $reservedWordName) === 0) {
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
