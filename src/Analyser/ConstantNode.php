<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser;

use Boundwize\StructArmed\Analyser\NodeConcern\SharedStrings;

final readonly class ConstantNode
{
    public function __construct(
        public string $name,
        public string $visibility = 'public',
        public bool $hasExplicitVisibility = false,
        public int $line = 0,
    ) {
    }

    /**
     * @param array{name: string, visibility: string, hasExplicitVisibility: bool, line: int} $data
     */
    public function __unserialize(array $data): void
    {
        ['name' => $name, 'visibility' => $visibility] = $data;

        if (SharedStrings::$strings !== null) {
            $name       = SharedStrings::$strings[$name] ??= $name;
            $visibility = SharedStrings::$strings[$visibility] ??= $visibility;
        }

        $this->name                  = $name;
        $this->visibility            = $visibility;
        $this->hasExplicitVisibility = $data['hasExplicitVisibility'];
        $this->line                  = $data['line'];
    }
}
