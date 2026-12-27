<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Cache;

use Boundwize\StructArmed\Analyser\AnonymousClassNode;
use Boundwize\StructArmed\Analyser\AnonymousFunctionNode;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\ClassSignature;
use Boundwize\StructArmed\Analyser\ConstantNode;
use Boundwize\StructArmed\Analyser\EnumCaseNode;
use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Analyser\FunctionNode;
use Boundwize\StructArmed\Analyser\MethodNode;
use Boundwize\StructArmed\Analyser\PropertyNode;
use Boundwize\StructArmed\Composer\ComposerJsonProvider;
use Boundwize\StructArmed\Rule\RuleViolation;
use Boundwize\StructArmed\Rule\RuleViolationCollection;
use UnexpectedValueException;

use function array_is_list;
use function array_map;
use function array_values;
use function bin2hex;
use function count;
use function fclose;
use function feof;
use function fgets;
use function file_exists;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fwrite;
use function hash;
use function is_array;
use function is_bool;
use function is_dir;
use function is_file;
use function is_float;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use function mkdir;
use function preg_match;
use function random_bytes;
use function rename;
use function rmdir;
use function rtrim;
use function scandir;
use function sprintf;
use function str_ends_with;
use function strlen;
use function substr;
use function unlink;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_PRESERVE_ZERO_FRACTION;
use const JSON_THROW_ON_ERROR;
use const SCANDIR_SORT_NONE;

/**
 * @internal
 */
final class AnalysisResultCache
{
    /**
     * Marker file recording the cache format version and the config and
     * structarmed version hashes the cache contents were built with. Never
     * collides with payload files: those are named by hex hash keys or an
     * "analysis-nodes-" prefix.
     */
    private const METADATA_FILE = '_metadata.json';

    /**
     * Format version of the result and analysis-node payload files. Bump it
     * whenever their shape, naming, or reference semantics change. It is recorded in
     * the metadata marker, so older caches are cleared on their next use.
     */
    public const FORMAT_VERSION = 38;

    /** Bytes of violation records gathered before each write. */
    private const WRITE_BUFFER_BYTES = 65536;

    private readonly string $cacheDirectory;

    /** Hash of the project composer.json: its PSR-4 mappings decide layer assignments. */
    private readonly string $composerHash;

    private bool $isCacheInitialised = false;

    public function __construct(
        string $basePath,
        private FileHashProvider $fileHashProvider,
        ?string $cacheDirectory = null,
        private readonly string $configHash = '',
        private readonly string $composerGeneratedVersionHash = '',
        private readonly ComposerJsonProvider $composerJsonProvider = new ComposerJsonProvider(),
    ) {
        $this->cacheDirectory = CachePathFactory::getPath($cacheDirectory, $basePath);
        $composerFile         = rtrim($basePath, '/') . '/composer.json';
        $this->composerHash   = $fileHashProvider->hash($composerFile);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function load(string $key, array $metadata): ?RuleViolationCollection
    {
        $stream = @fopen($this->path($key), 'rb');

        if ($stream === false) {
            return null;
        }

        try {
            $header = $this->readHeader($stream);

            if (($header['metadata'] ?? null) !== $metadata) {
                return null;
            }

            $violationCount = $header['violationCount'] ?? null;

            if (! is_int($violationCount) || $violationCount < 0) {
                return null;
            }

            if (! $this->areComposerFilesUnchanged($header['composerFiles'] ?? null)) {
                return null;
            }

            if (! $this->areComposerFilesStillMissing($header['missingComposerFiles'] ?? null)) {
                return null;
            }

            $ruleViolationCollection = new RuleViolationCollection();

            for ($index = 0; $index < $violationCount; ++$index) {
                $record = $this->readRecord($stream, $index + 1 < $violationCount);

                if ($record === null) {
                    return null;
                }

                $ruleViolation = $this->ruleViolationFromArray($record);

                if (! $ruleViolation instanceof RuleViolation) {
                    return null;
                }

                $ruleViolationCollection->add($ruleViolation);
            }

            // A truncated write or extra records must never become a cache hit.
            $closingLine = fgets($stream);

            if (
                $closingLine === false
                || rtrim($closingLine, "\r\n") !== ']}'
                || fgets($stream) !== false
                || ! feof($stream)
            ) {
                return null;
            }

            return $ruleViolationCollection;
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function store(string $key, array $metadata, RuleViolationCollection $ruleViolationCollection): void
    {
        $this->ensureCacheInitialised();

        // Rules may read a composer.json nested below the project one, which
        // the metadata does not hash: record every one consulted by the
        // analysis so that load() notices when any of them changes.
        $composerFiles = [];

        foreach ($this->composerJsonProvider->files() as $composerFile) {
            $composerFiles[$composerFile] = $this->fileHashProvider->hash($composerFile);
        }

        // Concurrent runs can share a key: write a private temporary file and
        // rename it into place, so that a reader or another writer only ever
        // sees one run's complete payload, never a mix of two.
        $path          = $this->path($key);
        $temporaryPath = sprintf('%s.%s.tmp', $path, bin2hex(random_bytes(8)));
        $stream        = @fopen($temporaryPath, 'xb');

        if ($stream === false) {
            return;
        }

        $isWritten = false;

        try {
            // The header records the expected count so interrupted writes miss.
            // Missing composer.json candidates matter too: creating one changes
            // which project a rule resolves as the nearest base path.
            $header = json_encode([
                'metadata'             => $metadata,
                'composerFiles'        => $composerFiles,
                'missingComposerFiles' => $this->composerJsonProvider->missingFiles(),
                'violationCount'       => count($ruleViolationCollection),
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);

            $isWritten = $this->writeViolations($stream, $header, $ruleViolationCollection);
        } finally {
            fclose($stream);

            // A failed or partial write keeps the previous payload.
            if (! $isWritten || ! @rename($temporaryPath, $path)) {
                @unlink($temporaryPath);
            }
        }
    }

    /**
     * Writes are buffered: one fwrite() per violation is a system call each,
     * which made storing thousands of violations several times slower.
     *
     * @param resource $stream
     * @return bool Whether every byte was written
     */
    private function writeViolations(
        $stream,
        string $header,
        RuleViolationCollection $ruleViolationCollection,
    ): bool {
        // Leave the object open and write each array entry on its own line.
        // Binary mode keeps these LF endings unchanged on Windows too.
        $buffer         = substr($header, 0, -1) . ',"violations":[' . "\n";
        $violationCount = count($ruleViolationCollection);
        $written        = 0;
        $isWritten      = true;

        foreach ($ruleViolationCollection as $ruleViolation) {
            $record  = json_encode($ruleViolation->toArray(), JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
            $buffer .= $record . (++$written < $violationCount ? ",\n" : "\n");

            if (strlen($buffer) >= self::WRITE_BUFFER_BYTES) {
                $isWritten = fwrite($stream, $buffer) === strlen($buffer) && $isWritten;
                $buffer    = '';
            }
        }

        $buffer .= "]}\n";

        return fwrite($stream, $buffer) === strlen($buffer) && $isWritten;
    }

    /**
     * @param resource $stream
     * @return array<string, mixed>|null
     */
    private function readHeader($stream): ?array
    {
        $line = fgets($stream);

        if ($line === false) {
            return null;
        }

        // The first line opens the violations array. Close it temporarily to
        // decode just the metadata, without reading all violations into memory.
        $header = json_decode($line . ']}', true);

        return is_array($header) && $this->hasOnlyStringKeys($header) && ($header['violations'] ?? null) === []
            ? $header
            : null;
    }

    /**
     * @param resource $stream
     * @return array<string, mixed>|null
     */
    private function readRecord($stream, bool $hasNextRecord): ?array
    {
        $line = fgets($stream);

        if ($line === false) {
            return null;
        }

        $line = rtrim($line, "\r\n");

        if ($hasNextRecord) {
            if (! str_ends_with($line, ',')) {
                return null;
            }

            $line = substr($line, 0, -1);
        }

        $record = json_decode($line, true);

        return is_array($record) && $this->hasOnlyStringKeys($record) ? $record : null;
    }

    private function areComposerFilesStillMissing(mixed $missingComposerFiles): bool
    {
        if (! is_array($missingComposerFiles)) {
            return false;
        }

        foreach ($missingComposerFiles as $missingComposerFile) {
            if (! is_string($missingComposerFile) || file_exists($missingComposerFile)) {
                return false;
            }
        }

        return true;
    }

    private function areComposerFilesUnchanged(mixed $composerFiles): bool
    {
        if (! is_array($composerFiles)) {
            return false;
        }

        foreach ($composerFiles as $composerFile => $hash) {
            if ($this->fileHashProvider->hash((string) $composerFile) !== $hash) {
                return false;
            }
        }

        return true;
    }

    /**
     * Forgets the memoised file hashes and composer.json contents and keeps
     * every payload: files changed on disk during the run, e.g. by a fixer,
     * then miss their payload by content hash, while the others still hit.
     */
    public function forgetFileState(): void
    {
        $this->fileHashProvider->clear();
        $this->composerJsonProvider->clear();
    }

    public function clear(): void
    {
        $this->isCacheInitialised = false;
        $this->forgetFileState();

        if (! is_dir($this->cacheDirectory)) {
            return;
        }

        // Only remove files the cache writes itself, so a cache directory shared
        // with other files keeps them:
        //
        // - _metadata.json
        // - 8679959e514dd177bc6fd1830ee55b48.json                violation payloads
        // - 8679959e514dd177bc6fd1830ee55b48.json.<token>.tmp    violation payload left by an interrupted write
        // - analysis-nodes-0a489b7052209b1aa6ce9a7c07ce0627.json per-file payloads (0.17.0+)
        // - class-nodes-0a489b7052209b1aa6ce9a7c07ce0627.json    per-file payloads (pre 0.17.0: to be cleared later)
        // - structarmed-worker-*                                 worker temp files left by an interrupted run
        //
        // scandir() reads the directory literally: glob() would treat "[" or "]"
        // in the cache directory as a pattern and match a neighbouring directory
        $filenames = @scandir($this->cacheDirectory, SCANDIR_SORT_NONE);
        if ($filenames === false) {
            throw new UnexpectedValueException(sprintf('Failed to read directory [%s].', $this->cacheDirectory));
        }

        foreach ($filenames as $filename) {
            $path = $this->cacheDirectory . '/' . $filename;
            if (! is_file($path)) {
                continue;
            }

            if (
                $filename === self::METADATA_FILE
                || preg_match(
                    '/^(?:(?:analysis-nodes-|class-nodes-)?[a-f0-9]{32}\.json(?:\.[a-f0-9]{16}\.tmp)?'
                    . '|structarmed-worker-.+)$/',
                    $filename,
                ) === 1
            ) {
                unlink($path);
            }
        }

        // only remove the cache directory if it is empty: rmdir() refuses a
        // non-empty directory atomically, so a concurrent run's files keep it
        @rmdir($this->cacheDirectory);
    }

    public function getCacheDirectory(): string
    {
        return $this->cacheDirectory;
    }

    /**
     * @param list<string> $files
     */
    public function forFiles(array $files): self
    {
        $cache                   = clone $this;
        $cache->fileHashProvider = $this->fileHashProvider->forFiles($files);

        return $cache;
    }

    /**
     * Compares against the single metadata marker instead of scanning every
     * payload, so the check stays O(1) regardless of cache size. A populated
     * cache without a marker, or with a marker from an older cache format
     * version, must be invalidated.
     */
    public function shouldInvalidate(): bool
    {
        if (! is_dir($this->cacheDirectory)) {
            return false;
        }

        $payload = $this->readPath($this->cacheDirectory . '/' . self::METADATA_FILE);

        return ($payload['version'] ?? null) !== self::FORMAT_VERSION
            || ($payload['configHash'] ?? null) !== $this->configHash
            || ($payload['composerGeneratedVersionHash'] ?? null) !== $this->composerGeneratedVersionHash
            || ($payload['composerHash'] ?? null) !== $this->composerHash;
    }

    private function ensureCacheInitialised(): void
    {
        if ($this->isCacheInitialised) {
            return;
        }

        if (! is_dir($this->cacheDirectory)) {
            mkdir($this->cacheDirectory, 0777, true);
        }

        $metadataFile = $this->cacheDirectory . '/' . self::METADATA_FILE;

        if (! file_exists($metadataFile)) {
            file_put_contents($metadataFile, json_encode([
                'version'                      => self::FORMAT_VERSION,
                'configHash'                   => $this->configHash,
                'composerGeneratedVersionHash' => $this->composerGeneratedVersionHash,
                'composerHash'                 => $this->composerHash,
            ], JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
        }

        $this->isCacheInitialised = true;
    }

    /**
     * @return ($withFileAnalysis is true ? array{
     *     classNodes: list<ClassNode>,
     *     anonymousClassNodes: list<AnonymousClassNode>,
     *     fileReferences: list<string>,
     *     fileInstantiations: list<string>,
     *     functionNodes: list<FunctionNode>,
     *     anonymousFunctionNodes: list<AnonymousFunctionNode>,
     *     fileAnalysis: FileAnalysis
     * } : array{
     *     classNodes: list<ClassNode>,
     *     anonymousClassNodes: list<AnonymousClassNode>,
     *     fileReferences: list<string>,
     *     fileInstantiations: list<string>,
     *     functionNodes: list<FunctionNode>,
     *     anonymousFunctionNodes: list<AnonymousFunctionNode>
     * })|null
     */
    public function loadAnalysisNodes(
        string $file,
        string $namespace,
        bool $withFileAnalysis = false,
        bool $withSignatures = false,
        bool $withFileReferences = true,
        bool $withDocblockDependencies = false,
    ): ?array {
        $payload = $this->analysisNodePayload($file, $namespace);

        // Docblock dependencies are merged into the dependency lists, so a
        // payload only serves the mode it was built in.
        if ($payload !== null && ($payload['withDocblockDependencies'] ?? false) !== $withDocblockDependencies) {
            return null;
        }

        // An empty signature list cannot tell "none declared" from "not
        // collected", so the payload records that it was collected.
        if ($payload === null || ($withSignatures && ($payload['hasSignatures'] ?? null) !== true)) {
            return null;
        }

        // File references and instantiations are collected unless a run opts
        // out, so the payload records when they were left out instead.
        if ($withFileReferences && ($payload['withoutFileReferences'] ?? null) === true) {
            return null;
        }

        $fileAnalysis = null;

        if ($withFileAnalysis) {
            $fileAnalysis = is_array($payload['fileAnalysis'] ?? null)
                ? $this->fileAnalysisFromArray($payload['fileAnalysis'], $file)
                : null;

            if (! $fileAnalysis instanceof FileAnalysis) {
                return null;
            }
        }

        $classNodes             = $this->classNodesFromPayload($payload, $file, $withSignatures);
        $anonymousClassNodes    = $this->anonymousClassNodesFromPayload($payload);
        $fileReferences         = $withFileReferences ? $this->stringsFromPayload($payload, 'fileReferences') : [];
        $fileInstantiations     = $withFileReferences ? $this->stringsFromPayload($payload, 'fileInstantiations') : [];
        $functionNodes          = $this->functionNodesFromPayload($payload, $file);
        $anonymousFunctionNodes = $this->anonymousFunctionNodesFromPayload($payload, $file);

        if (
            $classNodes === null
            || $anonymousClassNodes === null
            || $fileReferences === null
            || $fileInstantiations === null
            || $functionNodes === null
            || $anonymousFunctionNodes === null
        ) {
            return null;
        }

        $result = [
            'classNodes'             => $classNodes,
            'anonymousClassNodes'    => $anonymousClassNodes,
            'fileReferences'         => $fileReferences,
            'fileInstantiations'     => $fileInstantiations,
            'functionNodes'          => $functionNodes,
            'anonymousFunctionNodes' => $anonymousFunctionNodes,
        ];

        if ($fileAnalysis instanceof FileAnalysis) {
            $result['fileAnalysis'] = $fileAnalysis;
        }

        return $result;
    }

    /** @return array<string, mixed>|null */
    private function analysisNodePayload(string $file, string $namespace): ?array
    {
        $payload = $this->readPath($this->path($this->analysisNodesKey($file, $namespace)));

        if ($payload === null || ($payload['metadata'] ?? null) !== $this->fileHashProvider->hash($file)) {
            return null;
        }

        return $payload;
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<ClassNode>|null
     */
    private function classNodesFromPayload(array $payload, string $file, bool $withSignatures): ?array
    {
        if (! is_array($payload['nodes'] ?? null)) {
            return null;
        }

        $nodes = [];

        foreach ($payload['nodes'] as $node) {
            if (! is_array($node)) {
                return null;
            }

            $classNode = $this->classNodeFromArray($node, $file, $withSignatures);

            if (! $classNode instanceof ClassNode) {
                return null;
            }

            $nodes[] = $classNode;
        }

        return $nodes;
    }

    /**
     * @param list<ClassNode>          $classNodes
     * @param list<AnonymousClassNode> $anonymousClassNodes
     * @param list<string>             $fileReferences Class-like references made outside any
     *                                                 class-like scope in this file
     * @param list<string>             $fileInstantiations Class-like instantiations in this file
     * @param list<FunctionNode>          $functionNodes
     * @param list<AnonymousFunctionNode> $anonymousFunctionNodes
     */
    public function storeAnalysisNodes(
        string $file,
        string $namespace,
        array $classNodes,
        ?FileAnalysis $fileAnalysis = null,
        array $anonymousClassNodes = [],
        array $fileReferences = [],
        array $fileInstantiations = [],
        array $functionNodes = [],
        array $anonymousFunctionNodes = [],
        bool $withSignatures = false,
        bool $withFileReferences = true,
        bool $withDocblockDependencies = false,
    ): void {
        $this->ensureCacheInitialised();

        // The namespace is already part of the file name, so the payload
        // only carries the content hash it was built from.
        $payload = [
            'metadata' => $this->fileHashProvider->hash($file),
            'nodes'    => array_map($this->classNodeToArray(...), $classNodes),
        ];

        if ($withSignatures) {
            $payload['hasSignatures'] = true;
        }

        if (! $withFileReferences) {
            $payload['withoutFileReferences'] = true;
        }

        if ($withDocblockDependencies) {
            $payload['withDocblockDependencies'] = true;
        }

        // Most files have none of these; leave their keys out entirely.
        $lists = [
            'anonymousClassNodes'    => array_map($this->anonymousClassNodeToArray(...), $anonymousClassNodes),
            'fileReferences'         => $fileReferences,
            'fileInstantiations'     => $fileInstantiations,
            'functionNodes'          => array_map($this->functionNodeToArray(...), $functionNodes),
            'anonymousFunctionNodes' => array_map($this->anonymousFunctionNodeToArray(...), $anonymousFunctionNodes),
        ];

        foreach ($lists as $key => $list) {
            if ($list !== []) {
                $payload[$key] = $list;
            }
        }

        if ($fileAnalysis instanceof FileAnalysis) {
            $payload['fileAnalysis'] = $this->fileAnalysisToArray($fileAnalysis);
        }

        file_put_contents(
            $this->path($this->analysisNodesKey($file, $namespace)),
            json_encode($payload, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function readPath(string $path): ?array
    {
        if (! file_exists($path)) {
            return null;
        }

        $payload = json_decode((string) file_get_contents($path), true);

        return is_array($payload) && $this->hasOnlyStringKeys($payload) ? $payload : null;
    }

    /**
     * @param array<mixed, mixed> $violation
     */
    private function ruleViolationFromArray(array $violation): ?RuleViolation
    {
        $ruleKey             = $violation['rule'] ?? null;
        $message             = $violation['message'] ?? null;
        $file                = $violation['file'] ?? null;
        $line                = $violation['line'] ?? null;
        $className           = $violation['class'] ?? null;
        $layer               = $violation['layer'] ?? null;
        $method              = $violation['method'] ?? null;
        $constant            = $violation['constant'] ?? null;
        $property            = $violation['property'] ?? null;
        $function            = $violation['function'] ?? null;
        $largeNumericLiteral = $violation['largeNumericLiteral'] ?? null;
        $fixable             = $violation['fixable'] ?? false;

        if (
            ! is_string($ruleKey)
            || ! is_string($message)
            || ! is_string($file)
            || ! is_int($line)
            || ! is_string($className)
            || ($layer !== null && ! is_string($layer))
            || ($method !== null && ! is_string($method))
            || ($constant !== null && ! is_string($constant))
            || ($property !== null && ! is_string($property))
            || ($function !== null && ! is_string($function))
            || ($largeNumericLiteral !== null && ! is_string($largeNumericLiteral))
            || ! is_bool($fixable)
        ) {
            return null;
        }

        return new RuleViolation(
            message:   $message,
            file:      $file,
            line:      $line,
            className: $className,
            layer:     $layer,
            ruleKey:   $ruleKey,
            fixable:   $fixable,
            methodName: $method,
            constantName: $constant,
            propertyName: $property,
            functionName: $function,
            largeNumericLiteral: $largeNumericLiteral,
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<string>|null
     */
    private function stringsFromPayload(array $payload, string $key): ?array
    {
        $strings = $payload[$key] ?? [];

        return $this->isStringArray($strings) ? array_values($strings) : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function anonymousClassNodeToArray(AnonymousClassNode $anonymousClassNode): array
    {
        $node = [
            'file'                  => $anonymousClassNode->file,
            'line'                  => $anonymousClassNode->line,
            'extends'               => $anonymousClassNode->extends,
            'layer'                 => $anonymousClassNode->layer,
            'enclosingClassName'    => $anonymousClassNode->enclosingClassName,
            'enclosingFunctionName' => $anonymousClassNode->enclosingFunctionName,
            'attributes'            => $anonymousClassNode->attributes,
            'hasEmptyParentheses'   => $anonymousClassNode->hasEmptyParentheses,
            'isReadonly'            => $anonymousClassNode->isReadonly,
        ];

        $lists = [
            'implements'           => array_values($anonymousClassNode->implements),
            'traits'               => array_values($anonymousClassNode->traits),
            'layers'               => $anonymousClassNode->layers,
            'dependencies'         => $anonymousClassNode->dependencies,
            'nonClassDependencies' => $anonymousClassNode->nonClassDependencies,
            'methods'              => array_map($this->methodNodeToArray(...), $anonymousClassNode->methods),
            'constants'            => array_map($this->constantNodeToArray(...), $anonymousClassNode->constants),
            'properties'           => array_map($this->propertyNodeToArray(...), $anonymousClassNode->properties),
            'functionCalls'        => array_values($anonymousClassNode->functionCalls),
            'superglobals'         => array_values($anonymousClassNode->superglobals),
            'languageConstructs'   => array_values($anonymousClassNode->languageConstructs),
        ];

        foreach ($lists as $key => $list) {
            if ($list !== []) {
                $node[$key] = $list;
            }
        }

        return $node;
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<AnonymousClassNode>|null
     */
    private function anonymousClassNodesFromPayload(array $payload): ?array
    {
        $rawNodes = $payload['anonymousClassNodes'] ?? [];

        if (! is_array($rawNodes)) {
            return null;
        }

        $anonymousClassNodes = [];

        foreach ($rawNodes as $rawNode) {
            if (! is_array($rawNode)) {
                return null;
            }

            $file                  = $rawNode['file'] ?? null;
            $line                  = $rawNode['line'] ?? null;
            $extends               = $rawNode['extends'] ?? null;
            $implements            = $rawNode['implements'] ?? [];
            $traits                = $rawNode['traits'] ?? [];
            $layer                 = $rawNode['layer'] ?? null;
            $enclosingClassName    = $rawNode['enclosingClassName'] ?? null;
            $enclosingFunctionName = $rawNode['enclosingFunctionName'] ?? null;
            $attributes            = $rawNode['attributes'] ?? [];
            $hasEmptyParentheses   = $rawNode['hasEmptyParentheses'] ?? false;
            $layers                = $rawNode['layers'] ?? [];
            $isReadonly            = $rawNode['isReadonly'] ?? false;
            $dependencies          = $rawNode['dependencies'] ?? [];
            $nonClassDependencies  = $rawNode['nonClassDependencies'] ?? [];
            $functionCalls         = $rawNode['functionCalls'] ?? [];
            $superglobals          = $rawNode['superglobals'] ?? [];
            $languageConstructs    = $rawNode['languageConstructs'] ?? [];

            if (! $this->isStringArray($attributes)) {
                return null;
            }

            if (
                ! is_string($file)
                || ! is_int($line)
                || ($extends !== null && ! is_string($extends))
                || ($layer !== null && ! is_string($layer))
                || ($enclosingClassName !== null && ! is_string($enclosingClassName))
                || ($enclosingFunctionName !== null && ! is_string($enclosingFunctionName))
                || ! is_bool($hasEmptyParentheses)
                || ! is_bool($isReadonly)
            ) {
                return null;
            }

            if (
                ! $this->isStringArray($implements)
                || ! $this->isStringArray($traits)
                || ! $this->isStringArray($layers)
                || ! $this->isStringArray($dependencies)
                || ! $this->isStringArray($nonClassDependencies)
                || ! $this->isStringArray($functionCalls)
                || ! $this->isStringArray($superglobals)
                || ! $this->isStringArray($languageConstructs)
            ) {
                return null;
            }

            $methods    = $this->memberNodesFromArray($rawNode['methods'] ?? [], $this->methodNodeFromArray(...));
            $constants  = $this->memberNodesFromArray($rawNode['constants'] ?? [], $this->constantNodeFromArray(...));
            $properties = $this->memberNodesFromArray($rawNode['properties'] ?? [], $this->propertyNodeFromArray(...));

            if ($methods === null || $constants === null || $properties === null) {
                return null;
            }

            $anonymousClassNodes[] = new AnonymousClassNode(
                file:                  $file,
                line:                  $line,
                extends:               $extends,
                implements:            $implements,
                traits:                $traits,
                layer:                 $layer,
                enclosingClassName:    $enclosingClassName,
                enclosingFunctionName: $enclosingFunctionName,
                hasEmptyParentheses:   $hasEmptyParentheses,
                layers:                array_values($layers),
                isReadonly:            $isReadonly,
                dependencies:          array_values($dependencies),
                methods:               $methods,
                constants:             $constants,
                properties:            $properties,
                functionCalls:         array_values($functionCalls),
                superglobals:          array_values($superglobals),
                languageConstructs:    array_values($languageConstructs),
                nonClassDependencies:  array_values($nonClassDependencies),
                attributes: array_values($attributes),
            );
        }

        return $anonymousClassNodes;
    }

    /**
     * @return array<string, mixed>
     */
    private function functionNodeToArray(FunctionNode $functionNode): array
    {
        $node = [
            'functionName'  => $functionNode->functionName,
            'attributes'    => $functionNode->attributes,
            'isConditional' => $functionNode->isConditional,
        ];

        // Left out when empty, as the lists of the body are.
        if ($functionNode->classDependencies !== []) {
            $node['classDependencies'] = $functionNode->classDependencies;
        }

        return $node + $this->functionLikeBodyToArray(
            $functionNode->line,
            $functionNode->layer,
            $functionNode->hasReturnType,
            $functionNode->paramCount,
            $functionNode->cyclomaticComplexity,
            $functionNode->lineCount,
            $functionNode->dependencies,
            $functionNode->functionCalls,
            $functionNode->superglobals,
            $functionNode->languageConstructs,
            $functionNode->layers,
            $functionNode->nestingDepth,
        );
    }

    /**
     * The fields FunctionNode and AnonymousFunctionNode share. The file is
     * not stored: the payload belongs to one file, known when loading. Empty
     * lists and a nesting depth of 0 — the common case for a closure — are
     * left out and default on load, which keeps the many small function-like
     * entries small.
     *
     * @param list<string> $dependencies
     * @param string[]     $functionCalls
     * @param string[]     $superglobals
     * @param string[]     $languageConstructs
     * @param list<string> $layers
     * @return array<string, mixed>
     */
    private function functionLikeBodyToArray(
        int $line,
        ?string $layer,
        bool $hasReturnType,
        int $paramCount,
        int $cyclomaticComplexity,
        int $lineCount,
        array $dependencies,
        array $functionCalls,
        array $superglobals,
        array $languageConstructs,
        array $layers,
        int $nestingDepth,
    ): array {
        $body = [
            'line'                 => $line,
            'layer'                => $layer,
            'hasReturnType'        => $hasReturnType,
            'paramCount'           => $paramCount,
            'cyclomaticComplexity' => $cyclomaticComplexity,
            'lineCount'            => $lineCount,
        ];

        $lists = [
            'dependencies'       => $dependencies,
            'functionCalls'      => $functionCalls,
            'superglobals'       => $superglobals,
            'languageConstructs' => $languageConstructs,
            'layers'             => $layers,
        ];

        foreach ($lists as $key => $list) {
            if ($list !== []) {
                $body[$key] = array_values($list);
            }
        }

        if ($nestingDepth !== 0) {
            $body['nestingDepth'] = $nestingDepth;
        }

        return $body;
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<FunctionNode>|null
     */
    private function functionNodesFromPayload(array $payload, string $file): ?array
    {
        $rawNodes = $payload['functionNodes'] ?? [];

        if (! is_array($rawNodes)) {
            return null;
        }

        $functionNodes = [];

        foreach ($rawNodes as $rawNode) {
            if (! is_array($rawNode)) {
                return null;
            }

            $functionName  = $rawNode['functionName'] ?? null;
            $attributes    = $rawNode['attributes'] ?? [];
            $isConditional = $rawNode['isConditional'] ?? null;
            $body          = $this->functionLikeBodyFromArray($rawNode, $file);

            $classDependencies = $rawNode['classDependencies'] ?? [];

            if (! $this->isStringArray($attributes) || ! $this->isStringArray($classDependencies)) {
                return null;
            }

            if (! is_string($functionName) || ! is_bool($isConditional) || $body === null) {
                return null;
            }

            $functionNodes[] = new FunctionNode(
                functionName:         $functionName,
                file:                 $body['file'],
                line:                 $body['line'],
                layer:                $body['layer'],
                hasReturnType:        $body['hasReturnType'],
                paramCount:           $body['paramCount'],
                cyclomaticComplexity: $body['cyclomaticComplexity'],
                lineCount:            $body['lineCount'],
                dependencies:         $body['dependencies'],
                functionCalls:        $body['functionCalls'],
                superglobals:         $body['superglobals'],
                languageConstructs:   $body['languageConstructs'],
                layers:               $body['layers'],
                isConditional:        $isConditional,
                attributes: array_values($attributes),
                nestingDepth:         $body['nestingDepth'],
                classDependencies:    array_values($classDependencies),
            );
        }

        return $functionNodes;
    }

    /**
     * @return array<string, mixed>
     */
    private function anonymousFunctionNodeToArray(AnonymousFunctionNode $anonymousFunctionNode): array
    {
        return [
            'isArrowFunction'       => $anonymousFunctionNode->isArrowFunction,
            'isStatic'              => $anonymousFunctionNode->isStatic,
            'enclosingClassName'    => $anonymousFunctionNode->enclosingClassName,
            'enclosingFunctionName' => $anonymousFunctionNode->enclosingFunctionName,
            'usesThis'              => $anonymousFunctionNode->usesThis,
            'attributes'            => $anonymousFunctionNode->attributes,
            'requiresObjectBinding' => $anonymousFunctionNode->requiresObjectBinding,
        ] + $this->functionLikeBodyToArray(
            $anonymousFunctionNode->line,
            $anonymousFunctionNode->layer,
            $anonymousFunctionNode->hasReturnType,
            $anonymousFunctionNode->paramCount,
            $anonymousFunctionNode->cyclomaticComplexity,
            $anonymousFunctionNode->lineCount,
            $anonymousFunctionNode->dependencies,
            $anonymousFunctionNode->functionCalls,
            $anonymousFunctionNode->superglobals,
            $anonymousFunctionNode->languageConstructs,
            $anonymousFunctionNode->layers,
            $anonymousFunctionNode->nestingDepth,
        );
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<AnonymousFunctionNode>|null
     */
    private function anonymousFunctionNodesFromPayload(array $payload, string $file): ?array
    {
        $rawNodes = $payload['anonymousFunctionNodes'] ?? [];

        if (! is_array($rawNodes)) {
            return null;
        }

        $anonymousFunctionNodes = [];

        foreach ($rawNodes as $rawNode) {
            if (! is_array($rawNode)) {
                return null;
            }

            $isArrowFunction       = $rawNode['isArrowFunction'] ?? null;
            $isStatic              = $rawNode['isStatic'] ?? null;
            $enclosingClassName    = $rawNode['enclosingClassName'] ?? null;
            $enclosingFunctionName = $rawNode['enclosingFunctionName'] ?? null;
            $usesThis              = $rawNode['usesThis'] ?? null;
            $attributes            = $rawNode['attributes'] ?? [];
            $requiresObjectBinding = $rawNode['requiresObjectBinding'] ?? null;
            $body                  = $this->functionLikeBodyFromArray($rawNode, $file);

            if (! $this->isStringArray($attributes)) {
                return null;
            }

            if (
                ! is_bool($isArrowFunction)
                || ! is_bool($isStatic)
                || ! is_bool($usesThis)
                || ! is_bool($requiresObjectBinding)
                || ($enclosingClassName !== null && ! is_string($enclosingClassName))
                || ($enclosingFunctionName !== null && ! is_string($enclosingFunctionName))
                || $body === null
            ) {
                return null;
            }

            $anonymousFunctionNodes[] = new AnonymousFunctionNode(
                file:                  $body['file'],
                line:                  $body['line'],
                layer:                 $body['layer'],
                isArrowFunction:       $isArrowFunction,
                isStatic:              $isStatic,
                enclosingClassName:    $enclosingClassName,
                enclosingFunctionName: $enclosingFunctionName,
                usesThis:              $usesThis,
                hasReturnType:         $body['hasReturnType'],
                paramCount:            $body['paramCount'],
                cyclomaticComplexity:  $body['cyclomaticComplexity'],
                lineCount:             $body['lineCount'],
                dependencies:          $body['dependencies'],
                functionCalls:         $body['functionCalls'],
                superglobals:          $body['superglobals'],
                languageConstructs:    $body['languageConstructs'],
                layers:                $body['layers'],
                requiresObjectBinding: $requiresObjectBinding,
                attributes: array_values($attributes),
                nestingDepth:          $body['nestingDepth'],
            );
        }

        return $anonymousFunctionNodes;
    }

    /**
     * The fields FunctionNode and AnonymousFunctionNode share, type-checked.
     *
     * @param array<mixed, mixed> $node
     * @return array{
     *     file: string,
     *     line: int,
     *     layer: string|null,
     *     hasReturnType: bool,
     *     paramCount: int,
     *     cyclomaticComplexity: int,
     *     lineCount: int,
     *     dependencies: list<string>,
     *     functionCalls: list<string>,
     *     superglobals: list<string>,
     *     languageConstructs: list<string>,
     *     layers: list<string>,
     *     nestingDepth: int
     * }|null
     */
    private function functionLikeBodyFromArray(array $node, string $file): ?array
    {
        $line                 = $node['line'] ?? null;
        $layer                = $node['layer'] ?? null;
        $hasReturnType        = $node['hasReturnType'] ?? null;
        $paramCount           = $node['paramCount'] ?? null;
        $cyclomaticComplexity = $node['cyclomaticComplexity'] ?? null;
        $lineCount            = $node['lineCount'] ?? null;
        $dependencies         = $node['dependencies'] ?? [];
        $functionCalls        = $node['functionCalls'] ?? [];
        $superglobals         = $node['superglobals'] ?? [];
        $languageConstructs   = $node['languageConstructs'] ?? [];
        $layers               = $node['layers'] ?? [];
        $nestingDepth         = $node['nestingDepth'] ?? 0;

        if (
            ! is_int($line)
            || ($layer !== null && ! is_string($layer))
            || ! is_bool($hasReturnType)
            || ! is_int($paramCount)
            || ! is_int($cyclomaticComplexity)
            || ! is_int($lineCount)
            || ! $this->isStringArray($dependencies)
            || ! $this->isStringArray($functionCalls)
            || ! $this->isStringArray($superglobals)
            || ! $this->isStringArray($languageConstructs)
            || ! $this->isStringArray($layers)
            || ! is_int($nestingDepth)
        ) {
            return null;
        }

        return [
            'file'                 => $file,
            'line'                 => $line,
            'layer'                => $layer,
            'hasReturnType'        => $hasReturnType,
            'paramCount'           => $paramCount,
            'cyclomaticComplexity' => $cyclomaticComplexity,
            'lineCount'            => $lineCount,
            'dependencies'         => array_values($dependencies),
            'functionCalls'        => array_values($functionCalls),
            'superglobals'         => array_values($superglobals),
            'languageConstructs'   => array_values($languageConstructs),
            'layers'               => array_values($layers),
            'nestingDepth'         => $nestingDepth,
        ];
    }

    /**
     * The file is not stored: the payload belongs to one file, known when
     * loading. Empty lists — most of a typical class's — and the rarely set
     * isApi and isInternal flags are left out and default on load.
     *
     * @return array<string, mixed>
     */
    private function classNodeToArray(ClassNode $classNode): array
    {
        $node = [
            'className'       => $classNode->className,
            'line'            => $classNode->line,
            'layer'           => $classNode->layer,
            'extends'         => $classNode->extends,
            'isAbstract'      => $classNode->isAbstract,
            'isFinal'         => $classNode->isFinal,
            'isInterface'     => $classNode->isInterface,
            'isTrait'         => $classNode->isTrait,
            'isEnum'          => $classNode->isEnum,
            'isReadonly'      => $classNode->isReadonly,
            'enumBackingType' => $classNode->enumBackingType,
        ];

        if ($classNode->isApi) {
            $node['isApi'] = true;
        }

        if ($classNode->isInternal) {
            $node['isInternal'] = true;
        }

        $lists = [
            'dependencies'         => $classNode->dependencies,
            'nonClassDependencies' => $classNode->nonClassDependencies,
            'constantFetches'      => $classNode->constantFetches,
            'signatures'           => array_map($this->classSignatureToArray(...), $classNode->signatures),
            'implements'           => array_values($classNode->implements),
            'interfaceExtends'     => array_values($classNode->interfaceExtends),
            'parentClasses'        => $classNode->parentClasses,
            'parentInterfaces'     => $classNode->parentInterfaces,
            'traits'               => array_values($classNode->traits),
            'methods'              => array_map($this->methodNodeToArray(...), $classNode->methods),
            'constants'            => array_map($this->constantNodeToArray(...), $classNode->constants),
            'properties'           => array_map($this->propertyNodeToArray(...), $classNode->properties),
            'enumCases'            => array_map($this->enumCaseNodeToArray(...), $classNode->enumCases),
            'functionCalls'        => array_values($classNode->functionCalls),
            'superglobals'         => array_values($classNode->superglobals),
            'languageConstructs'   => array_values($classNode->languageConstructs),
            'layers'               => $classNode->layers,
            'attributes'           => $classNode->attributes,
        ];

        foreach ($lists as $key => $list) {
            if ($list !== []) {
                $node[$key] = $list;
            }
        }

        return $node;
    }

    /**
     * @param array<mixed, mixed> $node
     */
    private function classNodeFromArray(array $node, string $file, bool $withSignatures): ?ClassNode
    {
        $className            = $node['className'] ?? null;
        $line                 = $node['line'] ?? null;
        $layer                = $node['layer'] ?? null;
        $extends              = $node['extends'] ?? null;
        $isAbstract           = $node['isAbstract'] ?? null;
        $isFinal              = $node['isFinal'] ?? null;
        $isInterface          = $node['isInterface'] ?? null;
        $isTrait              = $node['isTrait'] ?? null;
        $isEnum               = $node['isEnum'] ?? null;
        $isReadonly           = $node['isReadonly'] ?? null;
        $isApi                = $node['isApi'] ?? false;
        $isInternal           = $node['isInternal'] ?? false;
        $dependencies         = $node['dependencies'] ?? [];
        $nonClassDependencies = $node['nonClassDependencies'] ?? [];
        $constantFetches      = $node['constantFetches'] ?? [];
        $implements           = $node['implements'] ?? [];
        $interfaceExtends     = $node['interfaceExtends'] ?? [];
        $parentClasses        = $node['parentClasses'] ?? [];
        $parentInterfaces     = $node['parentInterfaces'] ?? [];
        $traits               = $node['traits'] ?? [];
        $enumBackingType      = $node['enumBackingType'] ?? null;
        $functionCalls        = $node['functionCalls'] ?? [];
        $superglobals         = $node['superglobals'] ?? [];
        $languageConstructs   = $node['languageConstructs'] ?? [];
        $layers               = $node['layers'] ?? [];
        $attributes           = $node['attributes'] ?? [];

        if (
            ! is_string($className)
            || ! is_int($line)
            || $layer !== null && ! is_string($layer)
            || $extends !== null && ! is_string($extends)
            || ! is_bool($isAbstract)
            || ! is_bool($isFinal)
            || ! is_bool($isInterface)
            || ! is_bool($isTrait)
            || ! is_bool($isEnum)
            || ! is_bool($isReadonly)
            || ! is_bool($isApi)
            || ! is_bool($isInternal)
            || ! $this->isStringArray($dependencies)
            || ! $this->isStringArray($nonClassDependencies)
            || ! $this->isStringArray($constantFetches)
            || ! $this->isStringArray($implements)
            || ! $this->isStringArray($interfaceExtends)
            || ! $this->isStringArray($parentClasses)
            || ! $this->isStringArray($parentInterfaces)
            || ! $this->isStringArray($traits)
            || ! $this->isStringArray($functionCalls)
            || ! $this->isStringArray($superglobals)
            || ! $this->isStringArray($languageConstructs)
            || ! $this->isStringArray($layers)
            || ! $this->isStringArray($attributes)
        ) {
            return null;
        }

        $methods    = $this->memberNodesFromArray($node['methods'] ?? [], $this->methodNodeFromArray(...));
        $constants  = $this->memberNodesFromArray($node['constants'] ?? [], $this->constantNodeFromArray(...));
        $properties = $this->memberNodesFromArray($node['properties'] ?? [], $this->propertyNodeFromArray(...));
        $enumCases  = $this->memberNodesFromArray($node['enumCases'] ?? [], $this->enumCaseNodeFromArray(...));
        // Left out when no rule reads them, so a run sees the same nodes
        // whether or not an earlier run collected them.
        $signatures = $withSignatures
            ? $this->memberNodesFromArray($node['signatures'] ?? [], $this->classSignatureFromArray(...))
            : [];

        if (
            $methods === null
            || $constants === null
            || $properties === null
            || $enumCases === null
            || $signatures === null
            || ($enumBackingType !== null && ! is_string($enumBackingType))
        ) {
            return null;
        }

        return new ClassNode(
            className:          $className,
            file:               $file,
            line:               $line,
            layer:              $layer,
            extends:            $extends,
            isAbstract:         $isAbstract,
            isFinal:            $isFinal,
            isInterface:        $isInterface,
            isReadonly:         $isReadonly,
            isTrait:            $isTrait,
            dependencies:       array_values($dependencies),
            implements:         array_values($implements),
            traits:             array_values($traits),
            methods:            $methods,
            constants:          $constants,
            properties:         $properties,
            functionCalls:      array_values($functionCalls),
            superglobals:       array_values($superglobals),
            languageConstructs: array_values($languageConstructs),
            layers:             array_values($layers),
            isEnum:             $isEnum,
            interfaceExtends:   array_values($interfaceExtends),
            parentClasses:      array_values($parentClasses),
            parentInterfaces:   array_values($parentInterfaces),
            enumCases:          $enumCases,
            enumBackingType:    $enumBackingType,
            nonClassDependencies: array_values($nonClassDependencies),
            constantFetches:    array_values($constantFetches),
            isApi:              $isApi,
            isInternal:         $isInternal,
            signatures:         $signatures,
            attributes:         array_values($attributes),
        );
    }

    /**
     * @template TMember of MethodNode|ConstantNode|PropertyNode|EnumCaseNode|ClassSignature
     * @param callable(array<mixed, mixed>): (TMember|null) $memberFromArray
     * @return list<TMember>|null
     */
    private function memberNodesFromArray(mixed $rawMembers, callable $memberFromArray): ?array
    {
        if (! is_array($rawMembers)) {
            return null;
        }

        $members = [];

        foreach ($rawMembers as $rawMember) {
            if (! is_array($rawMember)) {
                return null;
            }

            $member = $memberFromArray($rawMember);

            if ($member === null) {
                return null;
            }

            $members[] = $member;
        }

        return $members;
    }

    /**
     * Members are stored as positional tuples: a class has many of them,
     * and their field names would otherwise be repeated for every one.
     * Changing a tuple's order or length is a format change: bump
     * FORMAT_VERSION, or a same-length reorder would load silently with
     * the wrong values.
     *
     * @return array{string, string, bool, bool, int, int, int, bool, int, bool, list<string>, int}
     */
    private function methodNodeToArray(MethodNode $methodNode): array
    {
        return [
            $methodNode->name,
            $methodNode->visibility,
            $methodNode->hasReturnType,
            $methodNode->isStatic,
            $methodNode->paramCount,
            $methodNode->cyclomaticComplexity,
            $methodNode->lineCount,
            $methodNode->hasExplicitVisibility,
            $methodNode->line,
            $methodNode->isMagic,
            $methodNode->overridableParameterNames,
            $methodNode->nestingDepth,
        ];
    }

    /**
     * @return array{string, string, bool, int}
     */
    private function constantNodeToArray(ConstantNode $constantNode): array
    {
        return [
            $constantNode->name,
            $constantNode->visibility,
            $constantNode->hasExplicitVisibility,
            $constantNode->line,
        ];
    }

    /**
     * @return array{string, string, bool, int}
     */
    private function propertyNodeToArray(PropertyNode $propertyNode): array
    {
        return [
            $propertyNode->name,
            $propertyNode->visibility,
            $propertyNode->hasExplicitVisibility,
            $propertyNode->line,
        ];
    }

    /**
     * @return array{string, int, int|string|null, bool}
     */
    private function enumCaseNodeToArray(EnumCaseNode $enumCaseNode): array
    {
        return [
            $enumCaseNode->name,
            $enumCaseNode->line,
            $enumCaseNode->value,
            $enumCaseNode->sharesLine,
        ];
    }

    /**
     * @return array{string, string, string, string, int, bool}
     */
    private function classSignatureToArray(ClassSignature $classSignature): array
    {
        return [
            $classSignature->type,
            $classSignature->name,
            $classSignature->kind,
            $classSignature->visibility,
            $classSignature->line,
            $classSignature->isPromoted,
        ];
    }

    /**
     * @param array<mixed, mixed> $signature
     */
    private function classSignatureFromArray(array $signature): ?ClassSignature
    {
        if (count($signature) !== 6 || ! array_is_list($signature)) {
            return null;
        }

        [$type, $name, $kind, $visibility, $line, $isPromoted] = $signature;

        if (
            ! is_string($type)
            || ! is_string($name)
            || ! is_string($kind)
            || ! is_string($visibility)
            || ! is_int($line)
            || ! is_bool($isPromoted)
        ) {
            return null;
        }

        return new ClassSignature($type, $name, $kind, $visibility, $line, $isPromoted);
    }

    /**
     * @param array<mixed, mixed> $method
     */
    private function methodNodeFromArray(array $method): ?MethodNode
    {
        if (count($method) !== 12 || ! array_is_list($method)) {
            return null;
        }

        [
            $name,
            $visibility,
            $hasReturnType,
            $isStatic,
            $paramCount,
            $cyclomaticComplexity,
            $lineCount,
            $hasExplicitVisibility,
            $line,
            $isMagic,
            $overridableParameterNames,
            $nestingDepth,
        ] = $method;

        if (
            ! is_string($name)
            || ! is_string($visibility)
            || ! is_bool($hasReturnType)
            || ! is_bool($isStatic)
            || ! is_int($paramCount)
            || ! is_int($cyclomaticComplexity)
            || ! is_int($lineCount)
            || ! is_bool($hasExplicitVisibility)
            || ! is_int($line)
            || ! is_bool($isMagic)
            || ! $this->isStringArray($overridableParameterNames)
            || ! is_int($nestingDepth)
        ) {
            return null;
        }

        return new MethodNode(
            name:                  $name,
            visibility:            $visibility,
            hasReturnType:         $hasReturnType,
            isStatic:              $isStatic,
            paramCount:            $paramCount,
            cyclomaticComplexity:  $cyclomaticComplexity,
            lineCount:             $lineCount,
            hasExplicitVisibility: $hasExplicitVisibility,
            line:                  $line,
            isMagic:               $isMagic,
            overridableParameterNames: array_values($overridableParameterNames),
            nestingDepth:          $nestingDepth,
        );
    }

    /**
     * @param array<mixed, mixed> $constant
     */
    private function constantNodeFromArray(array $constant): ?ConstantNode
    {
        if (count($constant) !== 4 || ! array_is_list($constant)) {
            return null;
        }

        [$name, $visibility, $hasExplicitVisibility, $line] = $constant;

        if (! is_string($name) || ! is_string($visibility) || ! is_bool($hasExplicitVisibility) || ! is_int($line)) {
            return null;
        }

        return new ConstantNode(
            name:                  $name,
            visibility:            $visibility,
            hasExplicitVisibility: $hasExplicitVisibility,
            line:                  $line,
        );
    }

    /**
     * @param array<mixed, mixed> $property
     */
    private function propertyNodeFromArray(array $property): ?PropertyNode
    {
        if (count($property) !== 4 || ! array_is_list($property)) {
            return null;
        }

        [$name, $visibility, $hasExplicitVisibility, $line] = $property;

        if (! is_string($name) || ! is_string($visibility) || ! is_bool($hasExplicitVisibility) || ! is_int($line)) {
            return null;
        }

        return new PropertyNode(
            name:                  $name,
            visibility:            $visibility,
            hasExplicitVisibility: $hasExplicitVisibility,
            line:                  $line,
        );
    }

    /**
     * @param array<mixed, mixed> $enumCase
     */
    private function enumCaseNodeFromArray(array $enumCase): ?EnumCaseNode
    {
        if (count($enumCase) !== 4 || ! array_is_list($enumCase)) {
            return null;
        }

        [$name, $line, $value, $sharesLine] = $enumCase;

        if (
            ! is_string($name)
            || ! is_int($line)
            || ($value !== null && ! is_int($value) && ! is_string($value))
            || ! is_bool($sharesLine)
        ) {
            return null;
        }

        return new EnumCaseNode(
            name:       $name,
            line:       $line,
            value:      $value,
            sharesLine: $sharesLine,
        );
    }

    /**
     * The file is not stored: the payload belongs to one file, known when
     * loading. Common scalars use a fixed positional list; append new fields
     * to that list and bump FORMAT_VERSION. The optional lists are empty for
     * most files and left out.
     *
     * @return array<string, mixed>
     */
    private function fileAnalysisToArray(FileAnalysis $fileAnalysis): array
    {
        $analysis = [
            'scalars' => [
                $fileAnalysis->hasUtf8Bom,
                $fileAnalysis->hasValidUtf8,
                $fileAnalysis->invalidPhpTagLine,
                $fileAnalysis->hasValidAst,
                $fileAnalysis->declaresSymbols,
                $fileAnalysis->hasSideEffects,
                $fileAnalysis->sideEffectLine,
            ],
        ];

        if ($fileAnalysis->nonCanonicalKeywordConstants !== []) {
            $analysis['nonCanonicalKeywordConstants'] = $fileAnalysis->nonCanonicalKeywordConstants;
        }

        if ($fileAnalysis->largeNumericLiterals !== []) {
            $analysis['largeNumericLiterals'] = $fileAnalysis->largeNumericLiterals;
        }

        if ($fileAnalysis->attributesWithEmptyParentheses !== []) {
            $analysis['attributesWithEmptyParentheses'] = $fileAnalysis->attributesWithEmptyParentheses;
        }

        return $analysis;
    }

    /** @param array<mixed, mixed> $analysis */
    private function fileAnalysisFromArray(array $analysis, string $file): ?FileAnalysis
    {
        $scalars = $analysis['scalars'] ?? null;

        if (! is_array($scalars) || count($scalars) !== 7 || ! array_is_list($scalars)) {
            return null;
        }

        [
            $hasUtf8Bom,
            $hasValidUtf8,
            $invalidPhpTagLine,
            $hasValidAst,
            $declaresSymbols,
            $hasSideEffects,
            $sideEffectLine,
        ] = $scalars;

        $nonCanonicalKeywordConstants   = $analysis['nonCanonicalKeywordConstants'] ?? [];
        $largeNumericLiterals           = $analysis['largeNumericLiterals'] ?? [];
        $attributesWithEmptyParentheses = $analysis['attributesWithEmptyParentheses'] ?? [];

        if (
            ! is_bool($hasUtf8Bom)
            || ! is_bool($hasValidUtf8)
            || ($invalidPhpTagLine !== null && ! is_int($invalidPhpTagLine))
            || ! is_bool($hasValidAst)
            || ! is_bool($declaresSymbols)
            || ! is_bool($hasSideEffects)
            || ! is_int($sideEffectLine)
            || ! $this->isLineAndStringList($nonCanonicalKeywordConstants)
            || ! $this->isLargeNumericLiteralList($largeNumericLiterals)
            || ! $this->isLineAndStringList($attributesWithEmptyParentheses)
        ) {
            return null;
        }

        return new FileAnalysis(
            file: $file,
            hasUtf8Bom: $hasUtf8Bom,
            hasValidUtf8: $hasValidUtf8,
            invalidPhpTagLine: $invalidPhpTagLine,
            hasValidAst: $hasValidAst,
            declaresSymbols: $declaresSymbols,
            hasSideEffects: $hasSideEffects,
            sideEffectLine: $sideEffectLine,
            nonCanonicalKeywordConstants: $nonCanonicalKeywordConstants,
            largeNumericLiterals: $largeNumericLiterals,
            attributesWithEmptyParentheses: $attributesWithEmptyParentheses,
        );
    }

    /**
     * The shape the keyword constant and attribute facts share: [line, text].
     *
     * @phpstan-assert-if-true list<array{int, string}> $value
     */
    private function isLineAndStringList(mixed $value): bool
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return false;
        }

        foreach ($value as $lineAndString) {
            if (
                ! is_array($lineAndString)
                || count($lineAndString) !== 2
                || ! is_int($lineAndString[0] ?? null)
                || ! is_string($lineAndString[1] ?? null)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @phpstan-assert-if-true list<array{int, string, int|float}> $value
     */
    private function isLargeNumericLiteralList(mixed $value): bool
    {
        if (! is_array($value) || ! array_is_list($value)) {
            return false;
        }

        foreach ($value as $largeNumericLiteral) {
            if (
                ! is_array($largeNumericLiteral)
                || count($largeNumericLiteral) !== 3
                || ! is_int($largeNumericLiteral[0] ?? null)
                || ! is_string($largeNumericLiteral[1] ?? null)
                || (! is_int($largeNumericLiteral[2] ?? null) && ! is_float($largeNumericLiteral[2] ?? null))
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<mixed, mixed> $array
     * @phpstan-assert-if-true array<string, mixed> $array
     */
    private function hasOnlyStringKeys(array $array): bool
    {
        foreach ($array as $key => $value) {
            if (! is_string($key)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @phpstan-assert-if-true array<int, string> $value
     */
    private function isStringArray(mixed $value): bool
    {
        if (! is_array($value)) {
            return false;
        }

        foreach ($value as $key => $item) {
            if (! is_int($key) || ! is_string($item)) {
                return false;
            }
        }

        return true;
    }

    private function path(string $key): string
    {
        return sprintf('%s/%s.json', $this->cacheDirectory, $key);
    }

    private function analysisNodesKey(string $file, string $namespace): string
    {
        return 'analysis-nodes-' . hash('xxh128', $namespace . "\0" . $file);
    }
}
