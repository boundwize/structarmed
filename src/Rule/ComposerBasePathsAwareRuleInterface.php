<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule;

/**
 * A composer.json rule that also evaluates the composer.json nested below the
 * project one, so the analyser can count the same files the rule reads.
 */
interface ComposerBasePathsAwareRuleInterface extends ComposerJsonRuleInterface
{
    /**
     * The directories whose composer.json the rule evaluates, project one first.
     *
     * @return list<string>
     */
    public function composerBasePaths(string $basePath): array;
}
