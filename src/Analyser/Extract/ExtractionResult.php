<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\Extract;

use Boundwize\StructArmed\Analyser\AnonymousClassNode;
use Boundwize\StructArmed\Analyser\AnonymousFunctionNode;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Analyser\FunctionNode;

/**
 * @internal
 */
final readonly class ExtractionResult
{
    /**
     * @param list<ClassNode>             $classNodes
     * @param array<string, FileAnalysis> $fileAnalyses
     * @param list<AnonymousClassNode>    $anonymousClassNodes
     * @param array<string, true>         $references Class-like and function references of every file,
     *                                                each kept once: files share most of them, and the
     *                                                usage passes only ask whether a name is referenced
     * @param array<string, true>         $instantiations Class-like instantiations (`new X`, with
     *                                                    self/static/parent resolved) of every file,
     *                                                    each kept once
     * @param list<FunctionNode>          $functionNodes
     * @param list<AnonymousFunctionNode> $anonymousFunctionNodes
     */
    public function __construct(
        public array $classNodes,
        public array $fileAnalyses,
        public array $anonymousClassNodes = [],
        public array $references = [],
        public array $instantiations = [],
        public array $functionNodes = [],
        public array $anonymousFunctionNodes = [],
    ) {
    }

    /** Nodes of this result first, then those of $other. */
    public function merge(self $other): self
    {
        return new self(
            [...$this->classNodes, ...$other->classNodes],
            $this->fileAnalyses + $other->fileAnalyses,
            [...$this->anonymousClassNodes, ...$other->anonymousClassNodes],
            $this->references + $other->references,
            $this->instantiations + $other->instantiations,
            [...$this->functionNodes, ...$other->functionNodes],
            [...$this->anonymousFunctionNodes, ...$other->anonymousFunctionNodes],
        );
    }
}
