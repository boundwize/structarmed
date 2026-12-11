<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\Composer;

use Boundwize\StructArmed\Composer\Psr4PathResolver;
use Boundwize\StructArmed\Rule\ComposerBasePathsAwareRuleInterface;

/**
 * Shared by AbstractComposerBasePathsRule and the rules that cannot extend it.
 *
 * @see ComposerBasePathsAwareRuleInterface
 */
trait ComposerBasePathsTrait
{
    /**
     * @param list<string> $sourcePaths Source paths whose nearest nested composer.json is checked too
     */
    public function __construct(
        protected readonly Psr4PathResolver $psr4PathResolver = new Psr4PathResolver(),
        protected readonly array $sourcePaths = [],
    ) {
    }

    /**
     * @return list<string>
     */
    public function composerBasePaths(string $basePath): array
    {
        return $this->psr4PathResolver->basePaths($basePath, $this->sourcePaths);
    }
}
