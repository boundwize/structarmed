<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser;

use function array_map;
use function get_object_vars;
use function is_array;

final readonly class FileAnalysis
{
    /**
     * The smallest value a numeric literal needs to be collected into
     * {@see $largeNumericLiterals}; a smaller one has no digits to group.
     */
    public const LARGE_NUMERIC_LITERAL_MINIMUM = 1_000;

    /**
     * @param list<array{int, string}> $nonCanonicalKeywordConstants `true`, `false`, and `null`
     *                                                               fetches not spelled in lowercase,
     *                                                               as [line, spelling as written]; a
     *                                                               leading `\` marks a fully
     *                                                               qualified form such as `\TRUE`.
     * @param list<array{int, string, int|float}> $largeNumericLiterals Numeric literals of at least
     *                                                               {@see LARGE_NUMERIC_LITERAL_MINIMUM},
     *                                                               as [line, spelling as written,
     *                                                               evaluated value].
     * @param list<array{int, string}> $attributesWithEmptyParentheses Attributes spelling `()` although
     *                                                               they pass no argument, as
     *                                                               [line, resolved attribute name].
     */
    public function __construct(
        public string $file,
        public bool $hasUtf8Bom,
        public bool $hasValidUtf8,
        public ?int $invalidPhpTagLine,
        public bool $hasValidAst,
        public bool $declaresSymbols,
        public bool $hasSideEffects,
        public int $sideEffectLine,
        public array $nonCanonicalKeywordConstants = [],
        public array $largeNumericLiterals = [],
        public array $attributesWithEmptyParentheses = [],
    ) {
    }

    /**
     * Worker results reach the coordinator through serialize(), and unserialize()
     * builds every array as a hash table. With one tuple per numeric literal that
     * is a table per literal, so they travel as one list per tuple position
     * instead, which {@see __unserialize()} joins again. A file without numeric
     * literals keeps its empty list.
     *
     * @return array<mixed>
     */
    public function __serialize(): array
    {
        $data = get_object_vars($this);

        if ($this->largeNumericLiterals === []) {
            return $data;
        }

        $lines     = [];
        $spellings = [];
        $values    = [];

        foreach ($this->largeNumericLiterals as [$line, $spelling, $value]) {
            $lines[]     = $line;
            $spellings[] = $spelling;
            $values[]    = $value;
        }

        $data['largeNumericLiterals'] = [$lines, $spellings, $values];

        return $data;
    }

    /**
     * @param array<string, mixed> $data
     * @phpstan-param array{largeNumericLiterals: array{list<int>, list<string>, list<int|float>}|array{}, ...} $data
     */
    public function __unserialize(array $data): void
    {
        // without a callback, array_map() builds one tuple from the values at each position
        if ($data['largeNumericLiterals'] !== []) {
            $data['largeNumericLiterals'] = array_map(null, ...$data['largeNumericLiterals']);
        }

        foreach ($data as $property => $value) {
            // the other lists are repacked; the joined tuples are packed already
            if ($property !== 'largeNumericLiterals' && is_array($value) && $value !== []) {
                $value = [...$value];
            }

            $this->{$property} = $value;
        }
    }
}
