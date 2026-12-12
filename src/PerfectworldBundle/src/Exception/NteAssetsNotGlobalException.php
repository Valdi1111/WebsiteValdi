<?php

namespace App\PerfectworldBundle\Exception;

/**
 * The NTE_Assets README states a datamine of another region ("> Version: 1.5.8 (CN)").
 *
 * The repository alternates between CN and Global datamines, so this is an expected state of the upstream
 * repository, not a broken one: the catalog build is aborted (only Global datamines match the ids and names
 * of the exports) and the scheduled update skips the run quietly until a Global datamine is published again.
 */
class NteAssetsNotGlobalException extends \RuntimeException
{
    public function __construct(
        private readonly string $sha,
        private readonly string $version,
        private readonly string $region,
    ) {
        parent::__construct(sprintf('NTE_Assets README at %s describes a %s datamine (version %s), not a Global one.', $sha, $region, $version));
    }

    public function getSha(): string
    {
        return $this->sha;
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getRegion(): string
    {
        return $this->region;
    }
}
