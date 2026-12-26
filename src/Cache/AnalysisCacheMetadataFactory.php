<?php

declare(strict_types=1);

namespace Boundwize\StructArmed\Cache;

use Boundwize\StructArmed\Version;
use Composer\InstalledVersions;

use function hash;
use function hash_final;
use function hash_init;
use function hash_update;
use function json_encode;
use function rtrim;
use function sort;

use const JSON_INVALID_UTF8_SUBSTITUTE;
use const JSON_THROW_ON_ERROR;
use const SORT_STRING;

/**
 * @internal
 */
final readonly class AnalysisCacheMetadataFactory
{
    public function __construct(private FileHashProvider $fileHashProvider)
    {
    }

    /**
     * @param list<string> $scanPaths
     * @param list<string> $files
     * @param bool         $withDocblockDependencies Whether docblock dependencies are collected
     * @param bool         $forbidsCircularDependencies Whether circular layer dependencies are reported
     * @param list<array{string, string}> $allowedCircularDependencyPairs Layer pairs left out of that check
     * @return array<string, mixed>
     */
    public function metadata(
        string $basePath,
        string $configPath,
        array $scanPaths,
        array $files,
        bool $withDocblockDependencies = false,
        bool $forbidsCircularDependencies = false,
        array $allowedCircularDependencyPairs = [],
    ): array {
        sort($files, SORT_STRING);

        $metadata = [
            'version'                      => 5,
            'basePath'                     => $basePath,
            'configPath'                   => $configPath,
            'configHash'                   => $this->fileHash($configPath),
            'composerGeneratedVersionHash' => $this->composerGeneratedVersionHash(),
            'composerHash'                 => $this->composerHash($basePath),
            'scanPaths'                    => $scanPaths,
            'filesHash'                    => $this->filesHash($files),
        ];

        // The option can follow a condition in the config, which leaves the
        // config hash as it is, so the violations are cached per mode.
        if ($withDocblockDependencies) {
            $metadata['withDocblockDependencies'] = true;
        }

        // The allowed pairs only matter while the check is on.
        if ($forbidsCircularDependencies) {
            $metadata['circularDependencies'] = $allowedCircularDependencyPairs;
        }

        return $metadata;
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function key(array $metadata): string
    {
        $key = [
            'version'                      => $metadata['version'] ?? null,
            'basePath'                     => $metadata['basePath'] ?? null,
            'configPath'                   => $metadata['configPath'] ?? null,
            'composerGeneratedVersionHash' => $metadata['composerGeneratedVersionHash'] ?? null,
            'scanPaths'                    => $metadata['scanPaths'] ?? [],
        ];

        // Added only when set, so the key of every other run stays as it was.
        if (isset($metadata['circularDependencies'])) {
            $key['circularDependencies'] = $metadata['circularDependencies'];
        }

        return hash('xxh128', json_encode($key, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }

    public function fileHash(string $path): string
    {
        return $this->fileHashProvider->hash($path);
    }

    /**
     * Files merged through Architecture::import() shape the config as much as
     * the config file itself, so a change to any of them must change the hash.
     *
     * @param list<string> $importedFiles
     */
    public function configHash(string $configPath, array $importedFiles): string
    {
        return $this->filesHash([$configPath, ...$importedFiles]);
    }

    /**
     * Cached analysis nodes store resolved layer assignments, which depend on the
     * composer.json PSR-4 mappings as well as the config, so both hashes must
     * key the namespace or a composer.json change would reuse stale layers.
     */
    public function analysisNodeCacheNamespace(string $basePath, string $configHash): string
    {
        return hash('xxh128', $configHash . "\0" . $this->composerHash($basePath));
    }

    /**
     * @param list<string> $files
     */
    private function filesHash(array $files): string
    {
        $hashContext = hash_init('xxh128');

        foreach ($files as $file) {
            hash_update($hashContext, $file . "\0" . $this->fileHashProvider->hash($file) . "\0");
        }

        return hash_final($hashContext);
    }

    private function composerHash(string $basePath): string
    {
        $composerFile = rtrim($basePath, '/') . '/composer.json';

        return $this->fileHash($composerFile);
    }

    public function composerGeneratedVersionHash(): string
    {
        $version = InstalledVersions::isInstalled(Version::PACKAGE_NAME)
            ? [
                'prettyVersion' => InstalledVersions::getPrettyVersion(Version::PACKAGE_NAME),
                'reference'     => InstalledVersions::getReference(Version::PACKAGE_NAME),
            ]
            : InstalledVersions::getRootPackage();

        return hash('xxh128', json_encode($version, JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR));
    }
}
