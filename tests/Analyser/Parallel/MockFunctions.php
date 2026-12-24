<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Analyser\Parallel;

use RuntimeException;

use function array_merge_recursive;
use function array_shift;
use function array_slice;
use function file_put_contents;
use function in_array;
use function is_array;
use function is_int;
use function iterator_to_array;
use function pcntl_exec;
use function serialize;
use function sprintf;
use function str_replace;
use function strlen;
use function trigger_error;

use const E_USER_WARNING;
use const PCNTL_EINTR;

// phpcs:disable
$GLOBALS['mock_proc_open']                 = false;
$GLOBALS['mock_proc_open_command']         = null;
$GLOBALS['mock_tempnam']                   = false;
$GLOBALS['mock_stream_select']             = false;
$GLOBALS['mock_fopen']                     = false;
$GLOBALS['mock_worker_result']             = null;
$GLOBALS['mock_tracked_tempnam_files']     = [];
$GLOBALS['mock_recorded_worker_results']   = null;
$GLOBALS['mock_stream_socket_pair']        = false;
$GLOBALS['mock_pcntl_fork']                = null;
$GLOBALS['mock_posix_kill']                = false;
$GLOBALS['mock_pcntl_waitpid_errors']      = [];
$GLOBALS['mock_pcntl_last_error']          = null;
$GLOBALS['mock_missing_functions']         = [];
$GLOBALS['mock_opcache_status']            = false;
$GLOBALS['mock_opcache_api_restricted']    = false;
// phpcs:enable

/**
 * @param list<string>|string $command
 * @param array<int, list<string>|resource> $descriptorspec
 * @param array<int, resource> $pipes
 */
function proc_open(array|string $command, array $descriptorspec, array|null &$pipes): mixed
{
    if ($GLOBALS['mock_proc_open'] === true) {
        return false;
    }

    if ($GLOBALS['mock_proc_open_command'] !== null) {
        /** @var list<string> $command */
        $command = $GLOBALS['mock_proc_open_command'];
    }

    return \proc_open($command, $descriptorspec, $pipes);
}

/**
 * A mocked proc_open() is only reached on the exec'd worker path, so its tests run without pcntl_fork().
 */
function function_exists(string $function): bool
{
    if (
        $function === 'pcntl_fork'
        && ($GLOBALS['mock_proc_open'] === true || $GLOBALS['mock_proc_open_command'] !== null)
    ) {
        return false;
    }

    if (in_array($function, (array) $GLOBALS['mock_missing_functions'], true)) {
        return false;
    }

    if ($function === 'opcache_get_status') {
        return true;
    }

    return \function_exists($function);
}

/**
 * Tests see no JIT unless they set a status, so the worker path does not depend on the php.ini of the run.
 *
 * @return array<string, mixed>|false
 */
function opcache_get_status(bool $includeScripts = true): array|false
{
    // what PHP does when opcache.restrict_api does not allow the calling script
    if ($GLOBALS['mock_opcache_api_restricted'] === true) {
        trigger_error('Zend OPcache API is restricted by "restrict_api" configuration directive', E_USER_WARNING);

        return false;
    }

    /** @var array<string, mixed>|false $status */
    $status = $GLOBALS['mock_opcache_status'];

    return $status;
}

function tempnam(string $directory, string $prefix): string|false
{
    if ($GLOBALS['mock_tempnam'] === true) {
        return false;
    }

    // an int allows that many successful calls before failing
    if (is_int($GLOBALS['mock_tempnam']) && $GLOBALS['mock_tempnam']-- <= 0) {
        return false;
    }

    $result = \tempnam($directory, $prefix);

    if ($result !== false) {
        /** @var list<string> $tracked */
        $tracked                               = $GLOBALS['mock_tracked_tempnam_files'];
        $tracked[]                             = str_replace('\\', '/', $result);
        $GLOBALS['mock_tracked_tempnam_files'] = $tracked;
    }

    return $result;
}

/**
 * @param array<int, resource>|null $read
 * @param array<int, resource>|null $write
 * @param array<int, resource>|null $except
 */
function stream_select(?array &$read, ?array &$write, ?array &$except, ?int $seconds): int|false
{
    if ($GLOBALS['mock_stream_select'] === true) {
        return false;
    }

    return \stream_select($read, $write, $except, $seconds);
}

/**
 * Only the coordinator opens a tracked file for reading: the output file of a worker.
 * A file that cannot be opened fails without the warning of the real call.
 *
 * @return resource|false
 */
function fopen(string $filename, string $mode): mixed
{
    if ($GLOBALS['mock_fopen'] === true) {
        return false;
    }

    if (
        $mode !== 'rb'
        || ! in_array(str_replace('\\', '/', $filename), (array) $GLOBALS['mock_tracked_tempnam_files'], true)
    ) {
        return \fopen($filename, $mode);
    }

    // a list records what every worker wrote, its chunks merged as the coordinator merges them
    if (is_array($GLOBALS['mock_recorded_worker_results'])) {
        $recordedResults                         = $GLOBALS['mock_recorded_worker_results'];
        $GLOBALS['mock_recorded_worker_results'] = null; // read() below opens the file through this mock

        /** @var list<array<string, mixed>> $chunks */
        $chunks                                  = iterator_to_array(WorkerResultFile::read($filename));
        $recordedResults[]                       = array_merge_recursive(...$chunks);
        $GLOBALS['mock_recorded_worker_results'] = $recordedResults;

        return \fopen($filename, $mode);
    }

    if ($GLOBALS['mock_worker_result'] !== null) {
        $data                          = serialize($GLOBALS['mock_worker_result']);
        $GLOBALS['mock_worker_result'] = null; // Reset after first read (outputFile)

        file_put_contents($filename, strlen($data) . "\n" . $data);
    }

    return \fopen($filename, $mode);
}

/**
 * @return array<resource>|false
 */
function stream_socket_pair(int $domain, int $type, int $protocol): array|false
{
    if ($GLOBALS['mock_stream_socket_pair'] === true) {
        return false;
    }

    return \stream_socket_pair($domain, $type, $protocol);
}

/**
 * An int is returned as the fork result (-1 failed, 0 pretends to be the child); a command
 * forks for real and replaces the child with it, so the child never runs PHPUnit's shutdown.
 */
function pcntl_fork(): int
{
    /** @var int|list<string>|null $mock */
    $mock = $GLOBALS['mock_pcntl_fork'];

    if ($mock === null) {
        return \pcntl_fork();
    }

    if (is_int($mock)) {
        return $mock;
    }

    $pid = \pcntl_fork();

    if ($pid === 0) {
        pcntl_exec($mock[0], array_slice($mock, 1));
    }

    return $pid;
}

/**
 * Only reached by a child pretended in-process; stops it before it kills the test runner.
 */
function posix_kill(int $processId, int $signal): bool
{
    if ($GLOBALS['mock_posix_kill'] === true) {
        throw new RuntimeException(sprintf('posix_kill(%d, %d)', $processId, $signal));
    }

    return \posix_kill($processId, $signal);
}

/**
 * Each queued error fails one call with -1: EINTR leaves the child for the retry,
 * any other error reaps it for real first, as if its status was collected elsewhere.
 */
function pcntl_waitpid(int $processId, mixed &$status): int
{
    /** @var list<int> $errors */
    $errors = $GLOBALS['mock_pcntl_waitpid_errors'];
    $error  = array_shift($errors);

    $GLOBALS['mock_pcntl_waitpid_errors'] = $errors;
    $GLOBALS['mock_pcntl_last_error']     = $error;

    if ($error === null) {
        return \pcntl_waitpid($processId, $status);
    }

    if ($error !== PCNTL_EINTR) {
        \pcntl_waitpid($processId, $status);
    }

    return -1;
}

function pcntl_get_last_error(): int
{
    /** @var int|null $error */
    $error = $GLOBALS['mock_pcntl_last_error'];

    return $error ?? \pcntl_get_last_error();
}
