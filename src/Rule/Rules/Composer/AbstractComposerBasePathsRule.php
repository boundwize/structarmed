<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\Composer;

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Rule\ComposerBasePathsAwareRuleInterface;
use Boundwize\StructArmed\Rule\MultipleProjectRuleViolationInterface;
use Boundwize\StructArmed\Rule\RuleViolation;

use function array_push;

/**
 * A rule evaluating the project composer.json and the nearest nested one of
 * each source path, one composer.json at a time.
 */
abstract readonly class AbstractComposerBasePathsRule implements
    MultipleProjectRuleViolationInterface,
    ComposerBasePathsAwareRuleInterface
{
    use ComposerBasePathsTrait;

    final public function evaluateProject(
        string $basePath,
        Architecture $architecture,
        array $skipPaths = []
    ): ?RuleViolation {
        return $this->evaluateProjectAll($basePath, $architecture, $skipPaths)[0] ?? null;
    }

    /**
     * @return list<RuleViolation>
     * @param list<string> $skipPaths
     */
    final public function evaluateProjectAll(string $basePath, Architecture $architecture, array $skipPaths = []): array
    {
        $violations = [];

        foreach ($this->composerBasePaths($basePath) as $composerBasePath) {
            array_push($violations, ...$this->evaluateComposerJson($composerBasePath));
        }

        return $violations;
    }

    /**
     * @return list<RuleViolation>
     */
    abstract protected function evaluateComposerJson(string $basePath): array;
}
