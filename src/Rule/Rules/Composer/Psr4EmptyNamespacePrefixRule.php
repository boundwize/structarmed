<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Rule\Rules\Composer;

use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Util\Path;

use function array_keys;
use function is_array;
use function is_string;
use function rtrim;
use function sprintf;
use function trim;

final readonly class Psr4EmptyNamespacePrefixRule extends AbstractComposerBasePathsRule
{
    /**
     * @return list<RuleViolation>
     */
    protected function evaluateComposerJson(string $basePath): array
    {
        $composer = $this->psr4PathResolver->composerConfig($basePath);

        if ($composer === null) {
            return [];
        }

        $composerFile = Path::normalise(rtrim($basePath, '/') . '/composer.json', canonicalise: true);

        $violations = [];

        foreach (['autoload', 'autoload-dev'] as $section) {
            $autoload = $composer[$section] ?? [];

            if (! is_array($autoload)) {
                continue;
            }

            $psr4 = $autoload['psr-4'] ?? [];

            if (! is_array($psr4)) {
                continue;
            }

            foreach (array_keys($psr4) as $namespace) {
                if (! is_string($namespace)) {
                    continue;
                }

                if (trim($namespace, '\\') !== '') {
                    continue;
                }

                $violations[] = new RuleViolation(
                    message:   sprintf(
                        'PSR-4 entry ["%s"] in %s has an empty namespace prefix;'
                            . ' declare a specific namespace prefix such as "App\\\\"',
                        $namespace,
                        $section
                    ),
                    file:      $composerFile,
                    line:      1,
                    className: '',
                    layer:     'Source',
                );
            }
        }

        return $violations;
    }
}
