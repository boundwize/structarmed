<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser;

use Boundwize\StructArmed\Analyser\NodeConcern\SharedStrings;

/**
 * One class-like type named by a member's signature. Its name and kind tell
 * which member: the type of a property, parameter, or typed constant, or a
 * method's return type.
 * A property declared by constructor promotion, and the parameter a private one
 * is also recorded as, are flagged as promoted.
 */
final readonly class ClassSignature
{
    public const PROPERTY = 'property';

    public const PARAM = 'param';

    public const METHOD = 'method';

    public const CONSTANT = 'constant';

    public function __construct(
        public string $type,
        public string $name,
        public string $kind,
        public string $visibility,
        public int $line,
        public bool $isPromoted = false,
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function __unserialize(array $data): void
    {
        $strings = &SharedStrings::$strings;
        /** @var string $type */
        $type = $data['type'];
        /** @var string $name */
        $name = $data['name'];
        /** @var string $kind */
        $kind = $data['kind'];
        /** @var string $visibility */
        $visibility = $data['visibility'];
        /** @var int $line */
        $line = $data['line'];
        /** @var bool $isPromoted */
        $isPromoted = $data['isPromoted'];

        if ($strings !== null) {
            $this->type       = $strings[$type] ??= $type;
            $this->name       = $strings[$name] ??= $name;
            $this->kind       = $strings[$kind] ??= $kind;
            $this->visibility = $strings[$visibility] ??= $visibility;
        } else {
            $this->type       = $type;
            $this->name       = $name;
            $this->kind       = $kind;
            $this->visibility = $visibility;
        }

        $this->line       = $line;
        $this->isPromoted = $isPromoted;
    }

    public function isExposed(): bool
    {
        return $this->visibility !== 'private';
    }
}
