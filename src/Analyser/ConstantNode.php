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
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $strings = &SharedStrings::$strings;
        /** @var string $name */
        $name = $data['name'];
        /** @var string $visibility */
        $visibility = $data['visibility'];
        /** @var bool $hasExplicitVisibility */
        $hasExplicitVisibility = $data['hasExplicitVisibility'];
        /** @var int $line */
        $line = $data['line'];

        if ($strings !== null) {
            $this->name       = $strings[$name] ??= $name;
            $this->visibility = $strings[$visibility] ??= $visibility;
        } else {
            $this->name       = $name;
            $this->visibility = $visibility;
        }

        $this->hasExplicitVisibility = $hasExplicitVisibility;
        $this->line                  = $line;
    }
}
