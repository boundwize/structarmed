<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\Composer;

use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Composer\Psr4PathResolver;
use Boundwize\StructArmed\Rule\ComposerBasePathsAwareRuleInterface;
use Boundwize\StructArmed\Rule\Fixer\JsonRecast\AbstractJsonRecastFixableRule;
use Boundwize\StructArmed\Rule\Fixer\JsonRecast\ObjectItemNode\RemoveMissingPsr4PathVisitor;
use Boundwize\StructArmed\Rule\MultipleProjectRuleViolationInterface;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Util\Path;

use function dirname;
use function implode;
use function is_dir;
use function rtrim;
use function sprintf;

final readonly class Psr4DirectoryExistsRule extends AbstractJsonRecastFixableRule implements
    MultipleProjectRuleViolationInterface,
    ComposerBasePathsAwareRuleInterface
{
    /**
     * @param list<string> $sourcePaths Source paths whose nearest nested composer.json is checked too
     */
    public function __construct(
        private Psr4PathResolver $psr4PathResolver = new Psr4PathResolver(),
        private array $sourcePaths = [],
    ) {
    }

    public function composerBasePaths(string $basePath): array
    {
        return $this->psr4PathResolver->basePaths($basePath, $this->sourcePaths);
    }

    public function evaluateProject(string $basePath, Architecture $architecture, array $skipPaths = []): ?RuleViolation
    {
        return $this->evaluateProjectAll($basePath, $architecture, $skipPaths)[0] ?? null;
    }

    /**
     * @return list<RuleViolation>
     * @param list<string> $skipPaths
     */
    public function evaluateProjectAll(string $basePath, Architecture $architecture, array $skipPaths = []): array
    {
        $violations = [];

        foreach ($this->composerBasePaths($basePath) as $composerBasePath) {
            $nonExistentPaths = [];

            foreach ($this->psr4PathResolver->paths($composerBasePath) as $autoloadPath) {
                if (! is_dir(Path::resolve($autoloadPath, $composerBasePath))) {
                    $nonExistentPaths[] = $autoloadPath;
                }
            }

            if ($nonExistentPaths === []) {
                continue;
            }

            $violations[] = $this->violation(
                sprintf(
                    'PSR-4 source path(s) [%s] declared in composer.json do not exist on disk',
                    implode(', ', $nonExistentPaths)
                ),
                Path::normalise(rtrim($composerBasePath, '/') . '/composer.json', canonicalise: true)
            );
        }

        return $violations;
    }

    private function violation(string $message, string $file): RuleViolation
    {
        return new RuleViolation(
            message:   $message,
            file:      $file,
            line:      1,
            className: '',
            layer:     'Source',
        );
    }

    protected function createFixerVisitor(RuleViolation $ruleViolation): RemoveMissingPsr4PathVisitor
    {
        return new RemoveMissingPsr4PathVisitor(dirname($ruleViolation->file));
    }
}
