<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\Parallel;

use Boundwize\StructArmed\Analyser\AnonymousClassNode;
use Boundwize\StructArmed\Analyser\AnonymousFunctionNode;
use Boundwize\StructArmed\Analyser\ClassNode;
use Boundwize\StructArmed\Analyser\Extract\ExtractionResult;
use Boundwize\StructArmed\Analyser\FileAnalysis;
use Boundwize\StructArmed\Analyser\FunctionNode;
use Boundwize\StructArmed\Analyser\NodeConcern\SharedStrings;
use Boundwize\StructArmed\Cache\AnalysisResultCache;
use Boundwize\StructArmed\Cache\CachePathFactory;
use Boundwize\StructArmed\Progress\ProgressHandlerInterface;
use PhpParser\ParserFactory;
use RuntimeException;

use function array_fill;
use function array_filter;
use function array_key_exists;
use function array_map;
use function array_pop;
use function array_push;
use function array_search;
use function array_sum;
use function arsort;
use function count;
use function dirname;
use function explode;
use function fclose;
use function feof;
use function fgets;
use function file_put_contents;
use function filesize;
use function fread;
use function implode;
use function is_array;
use function is_dir;
use function is_string;
use function min;
use function mkdir;
use function pcntl_wexitstatus;
use function pcntl_wifsignaled;
use function pcntl_wtermsig;
use function posix_getpid;
use function proc_close;
use function rmdir;
use function serialize;
use function sprintf;
use function stream_set_blocking;
use function unlink;
use function usleep;

use const PCNTL_EINTR;
use const PHP_BINARY;
use const PHP_OS_FAMILY;
use const PHP_VERSION_ID;
use const SIGKILL;
use const STREAM_IPPROTO_IP;
use const STREAM_PF_UNIX;
use const STREAM_SOCK_STREAM;

/**
 * @internal
 */
final readonly class ParallelAnalysisNodeExtractor
{
    /**
     * Anonymous node flags of {@see extract()}: the kinds its workers return.
     */
    public const WITH_ANONYMOUS_CLASSES = 1;

    public const WITH_ANONYMOUS_FUNCTIONS = 2;

    /**
     * Every function the fork path calls: disable_functions can remove any of them on its own.
     */
    private const FORK_REQUIRED_FUNCTIONS = [
        'pcntl_fork',
        'pcntl_get_last_error',
        'pcntl_waitpid',
        'pcntl_wifsignaled',
        'pcntl_wtermsig',
        'pcntl_wexitstatus',
        'posix_getpid',
        'posix_kill',
        'stream_socket_pair',
    ];

    /**
     * @param array<string, string|list<string>> $layers
     * @param array<string, array<string, mixed>> $layerPatterns
     * @phpstan-param array<string, array{
     *     pattern: string|list<string>,
     *     excludePattern: string|list<string|null>|null
     * }> $layerPatterns
     * @param array<string, list<string>> $layerExcludePaths
     */
    public function __construct(
        private string $basePath,
        private array $layers,
        private array $layerPatterns,
        private int $workerCount,
        private ?string $cacheDirectory = null,
        private ?AnalysisResultCache $analysisResultCache = null,
        private string $analysisNodeCacheNamespace = '',
        private array $layerExcludePaths = [],
    ) {
    }

    /** @param list<string> $files */
    public function extract(
        array $files,
        ?ProgressHandlerInterface $progressHandler = null,
        bool $withFileAnalysis = true,
        bool $withSignatures = false,
        bool $withFileReferences = true,
        bool $withDocblockDependencies = false,
        int $anonymousNodeFlags = self::WITH_ANONYMOUS_CLASSES | self::WITH_ANONYMOUS_FUNCTIONS,
    ): ExtractionResult {
        if ($files === []) {
            $progressHandler?->start(0);

            return new ExtractionResult([], []);
        }

        $totalFiles = count($files);
        /** @var positive-int $workerCount */
        $workerCount = min($this->workerCount, $totalFiles);

        $script         = dirname(__DIR__, 3) . '/bin/structarmed.php';
        $pending        = [];
        $emitProgress   = $progressHandler instanceof ProgressHandlerInterface;
        $cacheDirectory = CachePathFactory::getPath($this->cacheDirectory, $this->basePath);

        if (! is_dir($cacheDirectory)) {
            mkdir($cacheDirectory, 0777, true);
        }

        // A forked child inherits the loaded code, config and cache, so it skips the PHP
        // boot, autoload and payload (un)serialisation an exec'd worker pays for.
        $canFork = ! $this->isJitEnabled() && array_filter(
            self::FORK_REQUIRED_FUNCTIONS,
            // phpcs:disable SlevomatCodingStandard.Namespaces.ReferenceUsedNamesOnly.ReferenceViaFallbackGlobalName
            // to avoid error in test that mock it
            static fn (string $function): bool => ! function_exists($function),
            // phpcs:enable
        ) === [];

        if ($canFork) {
            // Loaded once here, the parser grammar is inherited by every forked
            // worker instead of being compiled again by each of them.
            (new ParserFactory())->createForNewestSupportedVersion();
        }

        $withAnonymousClasses   = ($anonymousNodeFlags & self::WITH_ANONYMOUS_CLASSES) !== 0;
        $withAnonymousFunctions = ($anonymousNodeFlags & self::WITH_ANONYMOUS_FUNCTIONS) !== 0;

        foreach ($this->buildWorkerBuckets($files, $workerCount) as $chunk) {
            $payload = [
                'basePath'                 => $this->basePath,
                'layers'                   => $this->layers,
                'layerPatterns'            => $this->layerPatterns,
                'layerExcludePaths'        => $this->layerExcludePaths,
                'files'                    => $chunk,
                'emitProgress'             => $emitProgress,
                'withFileAnalysis'         => $withFileAnalysis,
                'withSignatures'           => $withSignatures,
                'withFileReferences'       => $withFileReferences,
                'withDocblockDependencies' => $withDocblockDependencies,
                'withAnonymousClasses'     => $withAnonymousClasses,
                'withAnonymousFunctions'   => $withAnonymousFunctions,
                'cache'                    => $canFork
                    ? $this->analysisResultCache
                    : $this->analysisResultCache?->forFiles($chunk),
                'cacheNamespace'           => $this->analysisNodeCacheNamespace,
            ];

            if ($canFork) {
                $pending[] = $this->forkWorker($cacheDirectory, $chunk, $payload);

                continue;
            }

            [
                'inputFile'  => $inputFile,
                'outputFile' => $outputFile,
                'stderrFile' => $stderrFile,
            ] = $this->createWorkerFiles($cacheDirectory);

            file_put_contents($inputFile, serialize($payload));

            // phpcs:disable SlevomatCodingStandard.Namespaces.ReferenceUsedNamesOnly.ReferenceViaFallbackGlobalName
            // to avoid error in test that mock it
            $process = proc_open(
            // phpcs:enable
                [PHP_BINARY, $script, '--internal-worker', $inputFile, $outputFile],
                [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['file', $stderrFile, 'w'],
                ],
                $pipes,
            );

            if ($process === false) {
                $this->cleanup([$inputFile, $outputFile, $stderrFile]);

                throw new RuntimeException('Unable to start parallel analysis worker.');
            }

            /** @phpstan-var array{resource, resource} $pipes */
            fclose($pipes[0]);

            $pending[] = [
                'process'    => $process,
                'pid'        => null,
                'files'      => $chunk,
                'buffer'     => '',
                'inputFile'  => $inputFile,
                'outputFile' => $outputFile,
                'stderrFile' => $stderrFile,
                'stdoutPipe' => $pipes[1],
            ];
        }

        // A worker's first line is how many of its files it still has to parse
        // after hydrating the cached ones; summed, that is the progress total.
        if ($emitProgress) {
            $totalToParse = 0;

            foreach ($pending as $worker) {
                $totalToParse += (int) fgets($worker['stdoutPipe']);
            }

            $progressHandler->start($totalToParse);
        }

        foreach ($pending as $worker) {
            stream_set_blocking($worker['stdoutPipe'], false);
        }

        $nodes                  = [];
        $fileAnalyses           = [];
        $anonymousClassNodes    = [];
        $references             = [];
        $instantiations         = [];
        $functionNodes          = [];
        $anonymousFunctionNodes = [];
        $failures               = [];
        // Without progress the only event is a worker exiting, so wait for it instead of polling; with progress the
        // 5ms poll batches a worker's lines instead of waking once per parsed file. Windows selects a proc_open()
        // pipe only by its data since PHP 8.5 (GH-16889); before, fread() in the loop waits for the worker there.
        // @see https://github.com/php/php-src/commit/b614b4a69ae7bab13c39af2f4a01dea846dfa307
        $initCanSelect = ! $emitProgress && (PHP_OS_FAMILY !== 'Windows' || PHP_VERSION_ID >= 80500);

        // Workers return nodes that mostly name the same files, layers and
        // dependencies, so each string is kept once across all of them.
        SharedStrings::start();

        try {
            while ($pending !== []) {
                $anyActivity = false;

                // always re-init $canSelect as it can be modified to false by stream_select() failure
                $canSelect = $initCanSelect;

                if ($canSelect) {
                    $read   = array_map(static fn (array $worker): mixed => $worker['stdoutPipe'], $pending);
                    $write  = null;
                    $except = null;

                    // Blocks until a worker exits; a failed select falls back to this pass' poll sleep.
                    // phpcs:disable SlevomatCodingStandard.Namespaces.ReferenceUsedNamesOnly.ReferenceViaFallbackGlobalName
                    // to avoid error in test that mock it
                    $canSelect = stream_select($read, $write, $except, null) !== false;
                    // phpcs:enable
                }

                foreach ($pending as $key => $worker) {
                    // Only selected workers are read: fread() on a Windows pipe waits until that worker
                    // writes or exits.
                    if ($canSelect && ! isset($read[$key])) {
                        continue;
                    }

                    $stdoutPipe = $worker['stdoutPipe'];

                    $data = fread($stdoutPipe, 8192);
                    if ($data !== false && $data !== '') {
                        // One chunk index per parsed file; a read may end mid-line.
                        $lines                   = explode("\n", $worker['buffer'] . $data);
                        $pending[$key]['buffer'] = array_pop($lines);

                        foreach ($lines as $line) {
                            $file = $worker['files'][(int) $line] ?? null;

                            if ($file !== null) {
                                $progressHandler?->advance($file);
                            }
                        }

                        $anyActivity = true;
                    }

                    if (! feof($stdoutPipe)) {
                        continue;
                    }

                    // Pipe EOF means the worker exited and the OS closed its write end.
                    // proc_close() has not been called yet so waitpid() inside it correctly
                    // returns the real exit code (no double-waitpid race with proc_get_status).
                    fclose($stdoutPipe);

                    if ($worker['pid'] !== null) {
                        $exitCode = $this->reapForkedWorker($worker['pid']);
                    } else {
                        /** @phpstan-var resource $procResource */
                        $procResource = $worker['process'];
                        $exitCode     = proc_close($procResource);
                    }

                    try {
                        $result = null;

                        foreach (WorkerResultFile::read($worker['outputFile']) as $result) {
                            if (! is_array($result) || ! is_array($result['nodes'] ?? null)) {
                                break;
                            }

                            /** @var list<ClassNode> $workerNodes */
                            $workerNodes = $result['nodes'];
                            /** @var array<string, FileAnalysis> $workerFileAnalyses */
                            $workerFileAnalyses = $result['fileAnalyses'] ?? [];
                            /** @var list<AnonymousClassNode> $workerAnonymousClassNodes */
                            $workerAnonymousClassNodes = $result['anonymousClassNodes'] ?? [];
                            /** @var array<string, true> $workerReferences */
                            $workerReferences = $result['references'] ?? [];
                            /** @var array<string, true> $workerInstantiations */
                            $workerInstantiations = $result['instantiations'] ?? [];
                            /** @var list<FunctionNode> $workerFunctionNodes */
                            $workerFunctionNodes = $result['functionNodes'] ?? [];
                            /** @var list<AnonymousFunctionNode> $workerAnonymousFunctionNodes */
                            $workerAnonymousFunctionNodes = $result['anonymousFunctionNodes'] ?? [];

                            array_push($nodes, ...$workerNodes);
                            array_push($anonymousClassNodes, ...$workerAnonymousClassNodes);
                            array_push($functionNodes, ...$workerFunctionNodes);
                            array_push($anonymousFunctionNodes, ...$workerAnonymousFunctionNodes);
                            $fileAnalyses   += $workerFileAnalyses;
                            $references     += $workerReferences;
                            $instantiations += $workerInstantiations;
                        }

                        // A worker that died before writing a payload (OOM, fatal error, killed process) leaves an
                        // empty output file and a non-zero exit code; report the exit failure and stderr first instead
                        // of masking it behind a generic "invalid payload" protocol error.
                        if ($exitCode !== 0) {
                            throw $this->workerFailure(
                                is_array($result) && is_string($result['error'] ?? null)
                                    ? $result['error']
                                    : sprintf('worker exited with code %d', $exitCode),
                                $worker['stderrFile'],
                            );
                        }

                        if (
                            ! is_array($result)
                            || ! is_array($result['nodes'] ?? null)
                            || ! array_key_exists('error', $result)
                        ) {
                            throw new RuntimeException('Parallel analysis worker returned an invalid payload.');
                        }

                        $error = $result['error'];

                        if ($error !== null) {
                            if (! is_string($error)) {
                                throw new RuntimeException(
                                    'Parallel analysis worker returned an invalid error payload.'
                                );
                            }

                            throw $this->workerFailure($error, $worker['stderrFile']);
                        }
                    } catch (RuntimeException $runtimeException) {
                        $failures[] = sprintf('[worker #%d] %s', $key + 1, $runtimeException->getMessage());
                    } finally {
                        // Release the last chunk's array containers before loading the next worker's result.
                        unset(
                            $result,
                            $workerNodes,
                            $workerFileAnalyses,
                            $workerAnonymousClassNodes,
                            $workerReferences,
                            $workerInstantiations,
                            $workerFunctionNodes,
                            $workerAnonymousFunctionNodes,
                        );

                        $this->cleanup([
                            $worker['inputFile'],
                            $worker['outputFile'],
                            $worker['stderrFile'],
                        ]);
                    }

                    unset($pending[$key]);
                    $anyActivity = true;
                }

                if (! $anyActivity && ! $canSelect) {
                    usleep(5000);
                }
            }
        } finally {
            SharedStrings::stop();
        }

        // when --no-cache is used, the directory only held worker temporary files:
        // remove it best-effort, rmdir() refuses a non-empty directory atomically,
        // so a concurrent run's files or an existing cache keep it in place
        if (! $this->analysisResultCache instanceof AnalysisResultCache) {
            @rmdir($cacheDirectory);
        }

        if ($failures !== []) {
            throw new RuntimeException(implode("\n", $failures));
        }

        return new ExtractionResult(
            $nodes,
            $fileAnalyses,
            $anonymousClassNodes,
            $references,
            $instantiations,
            $functionNodes,
            $anonymousFunctionNodes,
        );
    }

    /**
     * Forked workers share the JIT buffer of the coordinator. With the tracing JIT, a worker
     * can die with SIGILL when two workers compile traces at the same time:
     * https://github.com/php/php-src/issues/26189
     */
    private function isJitEnabled(): bool
    {
        // phpcs:disable SlevomatCodingStandard.Namespaces.ReferenceUsedNamesOnly.ReferenceViaFallbackGlobalName
        // to avoid error in test that mock it
        if (! function_exists('opcache_get_status')) {
            return false;
        }

        // suppressed: opcache_get_status() emits an E_WARNING and returns false when the
        // opcache.restrict_api ini setting forbids the call, which is handled below as "no JIT"
        $status = @opcache_get_status(false);
        // phpcs:enable

        return is_array($status)
            && is_array($status['jit'] ?? null)
            && ($status['jit']['enabled'] ?? false) === true;
    }

    /**
     * Distributes files across worker buckets using the LPT (Longest Processing Time First) algorithm:
     * sort files largest-first, then assign each file to the worker with the smallest total byte load so far.
     * This minimises the gap between the slowest and fastest worker (makespan), giving near-optimal balance
     * even when one file is much larger than the rest.
     *
     * The first bucket takes the largest files up to an even share of the bytes before LPT starts, so
     * one worker pays the memory peak of parsing them instead of every worker getting one of them.
     *
     * @param list<string> $files
     * @param positive-int $workerCount
     * @return list<list<string>>
     */
    private function buildWorkerBuckets(array $files, int $workerCount): array
    {
        $fileSizes = [];
        foreach ($files as $file) {
            $fileSizes[$file] = @filesize($file) ?: 1;
        }

        arsort($fileSizes);

        $buckets     = array_fill(0, $workerCount, []);
        $bucketSizes = array_fill(0, $workerCount, 0);

        // The largest files fill one worker up to an even byte share first, so
        // only that worker pays their AST peaks; the rest are balanced by LPT.
        $share = array_sum($fileSizes) / $workerCount;

        foreach ($fileSizes as $file => $fileSize) {
            $minIdx = $bucketSizes[0] < $share
                ? 0
                : (int) array_search(min($bucketSizes), $bucketSizes, true);

            $buckets[$minIdx][]    = $file;
            $bucketSizes[$minIdx] += $fileSize;
        }

        return $buckets;
    }

    /**
     * @param list<string> $chunk
     * @param array<string, mixed> $payload
     * @return array{
     *     process: null,
     *     pid: int,
     *     files: list<string>,
     *     buffer: string,
     *     inputFile: string,
     *     outputFile: string,
     *     stderrFile: string,
     *     stdoutPipe: resource
     * }
     */
    private function forkWorker(string $cacheDirectory, array $chunk, array $payload): array
    {
        $outputFile = $this->temporaryFile($cacheDirectory);
        // phpcs:disable SlevomatCodingStandard.Namespaces.ReferenceUsedNamesOnly.ReferenceViaFallbackGlobalName
        // to avoid error in test that mock it
        $sockets = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        // phpcs:enable

        if ($sockets === false) {
            $this->cleanup([$outputFile]);

            throw new RuntimeException('Unable to start parallel analysis worker.');
        }

        [$parentSocket, $childSocket] = $sockets;

        // phpcs:disable SlevomatCodingStandard.Namespaces.ReferenceUsedNamesOnly.ReferenceViaFallbackGlobalName
        // to avoid error in test that mock it
        $pid = pcntl_fork();
        // phpcs:enable

        if ($pid === -1) {
            fclose($parentSocket);
            fclose($childSocket);
            $this->cleanup([$outputFile]);

            throw new RuntimeException('Unable to start parallel analysis worker.');
        }

        if ($pid === 0) {
            fclose($parentSocket);
            AnalysisNodeWorker::run($payload, $outputFile, $childSocket);
            fclose($childSocket);

            // The child shares the coordinator's state: exiting normally would run its
            // shutdown functions, destructors and output buffers a second time.
            // phpcs:disable SlevomatCodingStandard.Namespaces.ReferenceUsedNamesOnly.ReferenceViaFallbackGlobalName
            // to avoid error in test that mock it
            posix_kill(posix_getpid(), SIGKILL);
            // phpcs:enable
        }

        fclose($childSocket);

        return [
            'process'    => null,
            'pid'        => $pid,
            'files'      => $chunk,
            'buffer'     => '',
            'inputFile'  => '',
            'outputFile' => $outputFile,
            'stderrFile' => '',
            'stdoutPipe' => $parentSocket,
        ];
    }

    /**
     * A forked worker always ends by SIGKILL-ing itself after writing its payload, so that
     * signal counts as a normal exit; the payload then tells success from failure.
     */
    private function reapForkedWorker(int $pid): int
    {
        // phpcs:disable SlevomatCodingStandard.Namespaces.ReferenceUsedNamesOnly.ReferenceViaFallbackGlobalName
        // to avoid error in test that mock it
        do {
            $reapedPid = pcntl_waitpid($pid, $waitStatus);
        } while ($reapedPid === -1 && pcntl_get_last_error() === PCNTL_EINTR);

        // phpcs:enable

        // Any other failure (ECHILD: the status was collected elsewhere, e.g. a host SIGCHLD handler):
        // the worker has written its payload before the socket EOF, so that payload decides.
        if ($reapedPid === -1) {
            return 0;
        }

        /** @var int $status */
        $status = $waitStatus;

        if (pcntl_wifsignaled($status)) {
            $signal = pcntl_wtermsig($status);

            return $signal === SIGKILL ? 0 : 128 + $signal;
        }

        return (int) pcntl_wexitstatus($status);
    }

    private function workerFailure(string $error, string $stderrFile): RuntimeException
    {
        // phpcs:disable SlevomatCodingStandard.Namespaces.ReferenceUsedNamesOnly.ReferenceViaFallbackGlobalName
        // to avoid error in test that mock it
        $stderr = $stderrFile !== '' ? (string) file_get_contents($stderrFile) : '';
        // phpcs:enable

        return new RuntimeException(sprintf(
            "Parallel analysis worker failed: %s%s",
            $error,
            $stderr !== '' ? "\n" . $stderr : ''
        ));
    }

    /**
     * @return array{inputFile: string, outputFile: string, stderrFile: string}
     */
    private function createWorkerFiles(string $dir): array
    {
        $created = [];

        try {
            $created[]  = $inputFile = $this->temporaryFile($dir);
            $created[]  = $outputFile = $this->temporaryFile($dir);
            $stderrFile = $this->temporaryFile($dir);
        } catch (RuntimeException $runtimeException) {
            $this->cleanup($created);

            throw $runtimeException;
        }

        return [
            'inputFile'  => $inputFile,
            'outputFile' => $outputFile,
            'stderrFile' => $stderrFile,
        ];
    }

    private function temporaryFile(string $dir): string
    {
        // phpcs:disable SlevomatCodingStandard.Namespaces.ReferenceUsedNamesOnly.ReferenceViaFallbackGlobalName
        // to avoid error in test that mock it
        $file = tempnam($dir, 'structarmed-worker-');
        // phpcs:enable

        if ($file === false) {
            throw new RuntimeException('Unable to create temporary file for parallel analysis.');
        }

        return $file;
    }

    /**
     * @param list<string> $files
     */
    private function cleanup(array $files): void
    {
        foreach ($files as $file) {
            @unlink($file);
        }
    }
}
