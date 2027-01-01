<?php

namespace App\GryphlineBundle\Service\Catalog;

use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Reads the files of AkeData, the datamine of Endfield. Its manifest gives the TableCfg directory, where the tables of
 * the game are, of each published version.
 */
class AkeDataClient
{
    private const string MANIFEST_PATH = 'manifest.json';

    /** Relative TableCfg directory published by the manifest (e.g. "public/1.6.4/11944529-13/TableCfg"). */
    private const string TABLE_CFG_PATH_PATTERN = '#^[A-Za-z0-9_@-][A-Za-z0-9._@-]*(/[A-Za-z0-9_@-][A-Za-z0-9._@-]*)*$#';

    public function __construct(
        #[Target('gryphline.akedata.client')]
        private readonly HttpClientInterface $httpClient,
    ) {
    }

    /**
     * @param ?string $versionId id of the manifest, the latest version when null
     *
     * @return array{id: string, table_cfg_path: string}
     *
     * @throws \RuntimeException when the manifest cannot be read or has no such version
     */
    public function resolveVersion(?string $versionId = null): array
    {
        $manifest = $this->fetchJson(self::MANIFEST_PATH);

        $versionId ??= is_string($manifest['latest'] ?? null) && $manifest['latest'] !== '' ? $manifest['latest'] : null;
        if ($versionId === null) {
            throw new \RuntimeException('The AkeData manifest has no latest version.');
        }

        foreach (is_array($manifest['versions'] ?? null) ? $manifest['versions'] : [] as $version) {
            if (!is_array($version) || ($version['id'] ?? null) !== $versionId) {
                continue;
            }

            $tableCfgPath = is_string($version['tableCfgPath'] ?? null) ? trim($version['tableCfgPath'], '/') : '';
            if (!preg_match(self::TABLE_CFG_PATH_PATTERN, $tableCfgPath) || in_array('..', explode('/', $tableCfgPath), true)) {
                throw new \RuntimeException(sprintf('The AkeData manifest has no usable tableCfgPath for version "%s".', $versionId));
            }

            return ['id' => $versionId, 'table_cfg_path' => $tableCfgPath];
        }

        throw new \RuntimeException(sprintf('The AkeData manifest has no version "%s".', $versionId));
    }

    /**
     * @return array<int|string, mixed>
     *
     * @throws \RuntimeException when the file cannot be read
     */
    public function fetchJson(string $path): array
    {
        try {
            // toArray() decodes big integers as strings and fails on HTTP errors or invalid JSON
            return $this->httpClient->request('GET', '/' . $path)->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw new \RuntimeException(sprintf('AkeData file %s could not be read: %s', $path, $e->getMessage()), 0, $e);
        }
    }
}
