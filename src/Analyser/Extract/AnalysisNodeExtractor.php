<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\Extract;

use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeCollector;
use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeTraverser;
use Boundwize\StructArmed\Analyser\Capture\AnalysisNodeVisitor;
use Boundwize\StructArmed\Analyser\Capture\FileAnalysisProvider;
use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Cache\AnalysisResultCache;
use Boundwize\StructArmed\LayerResolver\ChainLayerResolver;
use Boundwize\StructArmed\LayerResolver\LayerResolverInterface;
use Boundwize\StructArmed\Progress\ProgressHandlerInterface;

use function array_fill_keys;
use function array_push;
use function array_slice;
use function count;

/**
 * @internal
 */
final readonly class AnalysisNodeExtractor
{
    /**
     * @param LayerResolverInterface   $layerResolver       Resolves no layers by default, which is enough
     *                                                      for rules that only need the file facts and
     *                                                      run outside the analyser.
     * @param AnalysisResultCache|null $analysisResultCache When given, every extracted file's nodes
     *                                                      are stored under $analysisNodeCacheNamespace.
     */
    public function __construct(
        private LayerResolverInterface $layerResolver = new ChainLayerResolver(),
        private FileAnalysisProvider $fileAnalysisProvider = new FileAnalysisProvider(),
        private ?AnalysisResultCache $analysisResultCache = null,
        private string $analysisNodeCacheNamespace = '',
    ) {
    }

    /**
     * Only files without a valid node-cache payload are parsed, and only those
     * count towards the progress total.
     *
     * @param bool $withFileReferences Whether the result carries the references and instantiations;
     *                                 only the rules that track class-like or function usage read them, and
     *                                 they can outweigh the rest of the node graph.
     * @param bool $withDocblockDependencies Whether docblock types count as dependencies, see
     *                                       {@see AnalysisNodeCollector}; a cached payload is only
     *                                       reused when it was built in the same mode.
     * @param list<string> $files
     */
    public function extract(
        array $files,
        ?ProgressHandlerInterface $progressHandler = null,
        bool $withFileAnalysis = true,
        bool $withSignatures = false,
        bool $withFileReferences = true,
        bool $withDocblockDependencies = false,
    ): ExtractionResult {
        [$cachedResult, $filesToParse] = $this->loadFromCache(
            $files,
            $withFileAnalysis,
            $withSignatures,
            $withFileReferences,
            $withDocblockDependencies,
        );

        $progressHandler?->start(count($filesToParse));

        if ($filesToParse === []) {
            return $cachedResult;
        }

        $analysisNodeCollector = new AnalysisNodeCollector(
            $this->layerResolver,
            $withFileAnalysis,
            $withSignatures,
            $withFileReferences,
            $withDocblockDependencies,
        );
        $nodeTraverser         = new AnalysisNodeTraverser(new AnalysisNodeVisitor($analysisNodeCollector));
        $fileAnalyses          = [];
        $references            = [];
        $instantiations        = [];
        $storedCounts          = [0, 0, 0, 0];
        $isCacheEnabled        = $this->analysisResultCache instanceof AnalysisResultCache;

        foreach ($filesToParse as $fileToParse) {
            try {
                $ast                            = $this->fileAnalysisProvider->ast($fileToParse, $withFileAnalysis);
                $nonCanonicalKeywordConstants   = [];
                $largeNumericLiterals                = [];
                $fileFunctions                  = [];
                $attributesWithEmptyParentheses = [];

                if ($ast !== null && $ast !== []) {
                    $analysisNodeCollector->setCurrentFile($fileToParse, $this->fileAnalysisProvider->tokens());
                    $resolvedAst = $nodeTraverser->traverse($ast);

                    // The same traversal ran NameResolver, so the file analysis
                    // reuses its AST instead of resolving names in a second walk.
                    if ($withFileAnalysis) {
                        $nonCanonicalKeywordConstants   = $analysisNodeCollector->getNonCanonicalKeywordConstants();
                        $largeNumericLiterals                = $analysisNodeCollector->getLargeNumericLiterals();
                        $fileFunctions                  = $analysisNodeCollector->getFileFunctions();
                        $attributesWithEmptyParentheses = $analysisNodeCollector->getAttributesWithEmptyParentheses();

                        $this->fileAnalysisProvider->replaceResolvedAst($fileToParse, $resolvedAst);
                    }
                }

                // Analysed after the traversal so the facts only the collector
                // records reach the file analysis without a second AST walk.
                if ($withFileAnalysis) {
                    $fileAnalyses[$fileToParse] = $this->fileAnalysisProvider->analyse(
                        $fileToParse,
                        $nonCanonicalKeywordConstants,
                        $largeNumericLiterals,
                        $fileFunctions,
                        $attributesWithEmptyParentheses,
                    );
                }
            } finally {
                if ($withFileAnalysis) {
                    $this->fileAnalysisProvider->releaseAst($fileToParse);
                }

                unset($ast, $resolvedAst);

                $progressHandler?->advance($fileToParse);
            }

            // Stored as soon as the file is done: a worker that writes its
            // whole bucket at the end collides with the others on the file
            // system, since file creation hardly runs in parallel.
            if ($isCacheEnabled) {
                $storedCounts = $this->storeFileNodes(
                    $this->analysisResultCache,
                    $analysisNodeCollector,
                    $fileToParse,
                    $fileAnalyses[$fileToParse] ?? null,
                    $storedCounts,
                    $withSignatures,
                    $withFileReferences,
                    $withDocblockDependencies,
                );
            }

            // Only the cache needs the names per file. The result keeps each
            // name once, so the copies other files repeat are released here.
            if ($withFileReferences) {
                $references     += array_fill_keys(
                    $analysisNodeCollector->getFileReferences()[$fileToParse] ?? [],
                    true
                );
                $instantiations += array_fill_keys(
                    $analysisNodeCollector->getFileInstantiations()[$fileToParse] ?? [],
                    true
                );

                $analysisNodeCollector->releaseFileReferences();
            }
        }

        $extractionResult = new ExtractionResult(
            $analysisNodeCollector->getClassNodes(),
            $fileAnalyses,
            $analysisNodeCollector->getAnonymousClassNodes(),
            $references,
            $instantiations,
            $analysisNodeCollector->getFunctionNodes(),
            $analysisNodeCollector->getAnonymousFunctionNodes(),
        );

        if (count($filesToParse) === count($files)) {
            return $extractionResult;
        }

        return $cachedResult->merge($extractionResult);
    }

    /**
     * Stores the nodes the collector appended for $file: every node of a file
     * is appended while that file is traversed, so they are the tail of each
     * list past the counts stored so far.
     *
     * @param array{int, int, int, int} $storedCounts
     * @return array{int, int, int, int}
     */
    private function storeFileNodes(
        AnalysisResultCache $analysisResultCache,
        AnalysisNodeCollector $analysisNodeCollector,
        string $file,
        ?FileAnalysis $fileAnalysis,
        array $storedCounts,
        bool $withSignatures,
        bool $withFileReferences,
        bool $withDocblockDependencies,
    ): array {
        [$classNodeCount, $anonymousClassNodeCount, $functionNodeCount, $anonymousFunctionNodeCount] = $storedCounts;

        $classNodes             = $analysisNodeCollector->getClassNodes();
        $anonymousClassNodes    = $analysisNodeCollector->getAnonymousClassNodes();
        $functionNodes          = $analysisNodeCollector->getFunctionNodes();
        $anonymousFunctionNodes = $analysisNodeCollector->getAnonymousFunctionNodes();

        $analysisResultCache->storeAnalysisNodes(
            $file,
            $this->analysisNodeCacheNamespace,
            array_slice($classNodes, $classNodeCount),
            $fileAnalysis,
            array_slice($anonymousClassNodes, $anonymousClassNodeCount),
            $analysisNodeCollector->getFileReferences()[$file] ?? [],
            $analysisNodeCollector->getFileInstantiations()[$file] ?? [],
            array_slice($functionNodes, $functionNodeCount),
            array_slice($anonymousFunctionNodes, $anonymousFunctionNodeCount),
            $withSignatures,
            $withFileReferences,
            $withDocblockDependencies,
        );

        return [
            count($classNodes),
            count($anonymousClassNodes),
            count($functionNodes),
            count($anonymousFunctionNodes),
        ];
    }

    /**
     * Hydrates every file with a valid node-cache payload; the rest still need parsing.
     *
     * @param list<string> $files
     * @return array{ExtractionResult, list<string>}
     */
    private function loadFromCache(
        array $files,
        bool $withFileAnalysis,
        bool $withSignatures,
        bool $withFileReferences,
        bool $withDocblockDependencies,
    ): array {
        if (! $this->analysisResultCache instanceof AnalysisResultCache) {
            return [new ExtractionResult([], []), $files];
        }

        $classNodes             = [];
        $fileAnalyses           = [];
        $anonymousClassNodes    = [];
        $references             = [];
        $instantiations         = [];
        $functionNodes          = [];
        $anonymousFunctionNodes = [];
        $filesToParse           = [];

        foreach ($files as $file) {
            $cachedResult = $this->analysisResultCache->loadAnalysisNodes(
                $file,
                $this->analysisNodeCacheNamespace,
                $withFileAnalysis,
                $withSignatures,
                $withFileReferences,
                $withDocblockDependencies,
            );

            if ($cachedResult === null) {
                $filesToParse[] = $file;
                continue;
            }

            array_push($classNodes, ...$cachedResult['classNodes']);
            array_push($anonymousClassNodes, ...$cachedResult['anonymousClassNodes']);
            array_push($functionNodes, ...$cachedResult['functionNodes']);
            array_push($anonymousFunctionNodes, ...$cachedResult['anonymousFunctionNodes']);

            $references     += array_fill_keys($cachedResult['fileReferences'], true);
            $instantiations += array_fill_keys($cachedResult['fileInstantiations'], true);

            if (isset($cachedResult['fileAnalysis'])) {
                $fileAnalyses[$file] = $cachedResult['fileAnalysis'];
            }
        }

        $cachedResult = new ExtractionResult(
            $classNodes,
            $fileAnalyses,
            $anonymousClassNodes,
            $references,
            $instantiations,
            $functionNodes,
            $anonymousFunctionNodes,
        );

        return [$cachedResult, $filesToParse];
    }
}
