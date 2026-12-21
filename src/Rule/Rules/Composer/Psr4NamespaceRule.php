<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\Composer;

use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Architecture;
use Boundwize\StructArmed\Composer\Psr4PathResolver;
use Boundwize\StructArmed\Rule\ProjectRuleInterface;
use Boundwize\StructArmed\Rule\RuleInterface;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Util\Path;

use function array_key_first;
use function array_unique;
use function arsort;
use function dirname;
use function ltrim;
use function max;
use function preg_match;
use function sprintf;
use function str_ends_with;
use function str_replace;
use function str_starts_with;
use function strlen;
use function substr;

final class Psr4NamespaceRule implements RuleInterface, ProjectRuleInterface
{
    private const IDENTIFIER = '[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*+';

    private const CLASS_NAME_PATTERN = '/^' . self::IDENTIFIER . '(?:\\\\' . self::IDENTIFIER . ')*+$/D';

    private ?string $projectBasePath = null;

    /** @var array<string, array<string, list<string>>> Base path => namespace => canonical directory prefixes */
    private array $mappingsByBasePath = [];

    public function __construct(
        private readonly string $layer,
        private readonly Psr4PathResolver $psr4PathResolver = new Psr4PathResolver(),
    ) {
    }

    public function appliesTo(ClassNode $classNode): bool
    {
        return $classNode->isInLayer($this->layer);
    }

    /**
     * Records the analysed project root so PSR-4 paths pointing outside it
     * (e.g. "../shared/src/") are still checked; project rules run before class rules.
     * Each analysis run starts here, so the memos are dropped: a fix pass may have
     * rewritten or created a composer.json since the previous run.
     */
    public function evaluateProject(string $basePath, Architecture $architecture, array $skipPaths = []): ?RuleViolation
    {
        $this->projectBasePath    = Path::normalise($basePath, canonicalise: true);
        $this->mappingsByBasePath = [];

        return null;
    }

    public function evaluate(ClassNode $classNode): ?RuleViolation
    {
        $expectedClassNames = $this->expectedClassNames($classNode->file);

        if ($expectedClassNames === [] || isset($expectedClassNames[$classNode->className])) {
            return null;
        }

        arsort($expectedClassNames);

        $expectedClassName = array_key_first($expectedClassNames);
        $format            = preg_match(self::CLASS_NAME_PATTERN, $expectedClassName) === 1
            ? '%s [%s] must match PSR-4 class [%s]'
            : '%s [%s] is in a file that maps to invalid PSR-4 class name [%s]';

        return new RuleViolation(
            message:   sprintf($format, $classNode->getType(), $classNode->className, $expectedClassName),
            file:      $classNode->file,
            line:      $classNode->line,
            className: $classNode->className,
            layer:     $classNode->layer,
        );
    }

    /**
     * @return array<string, int>
     */
    private function expectedClassNames(string $file): array
    {
        $file      = Path::normalise($file, canonicalise: true);
        $basePaths = array_unique([$this->projectBasePath, $this->psr4PathResolver->nearestBasePath(dirname($file))]);

        $candidates = [];

        foreach ($basePaths as $basePath) {
            if ($basePath === null) {
                continue;
            }

            foreach ($this->mappingsFor($basePath) as $namespace => $prefixes) {
                foreach ($prefixes as $prefix) {
                    if (! str_starts_with($file, $prefix)) {
                        continue;
                    }

                    $relativeClass = substr($file, strlen($prefix));

                    if (! str_ends_with($relativeClass, '.php')) {
                        continue;
                    }

                    $relativeClass = substr($relativeClass, 0, -4);
                    $relativeClass = str_replace('/', '\\', $relativeClass);

                    $className = $namespace . ltrim($relativeClass, '\\');

                    $candidates[$className] = max($candidates[$className] ?? 0, strlen($prefix));
                }
            }
        }

        return $candidates;
    }

    /**
     * PSR-4 paths are resolved once per base path, not once per class.
     *
     * @return array<string, list<string>> Namespace => canonical directory prefixes, each ending in a slash
     */
    private function mappingsFor(string $basePath): array
    {
        if (isset($this->mappingsByBasePath[$basePath])) {
            return $this->mappingsByBasePath[$basePath];
        }

        $mappings = [];

        foreach ($this->psr4PathResolver->namespacePaths($basePath) as $namespace => $paths) {
            foreach ($paths as $path) {
                $mappings[$namespace][] = Path::normalise(Path::resolve($path, $basePath), canonicalise: true) . '/';
            }
        }

        return $this->mappingsByBasePath[$basePath] = $mappings;
    }
}
