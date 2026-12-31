<?php

namespace App\CoreBundle\Service\FileManager;

use App\CoreBundle\Message\FileManager\FilesOperationInterface;
use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Activity\ActivityPublisher;
use App\CoreBundle\Service\Activity\OperationProgress;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * How far an operation of the files_async worker is, in bytes. Each one has a state of its own, so two of them wait one
 * behind the other: of() gives the one to read and write, the service itself is of none.
 *
 * @template M of FilesOperationInterface
 * @template T of array{id: string, status: 'queued'|'running'|'completed'|'failed'|'stopped', queued_at: string, started_at: ?string, ended_at: ?string}
 *
 * @extends OperationProgress<T>
 */
abstract class FilesOperationProgress extends OperationProgress
{
    /** @var M */
    protected FilesOperationInterface $operation;

    public function __construct(
        // Not a pool of its own: nobody but the panel and the worker needs it
        #[Target('core.activity.cache')]
        CacheItemPoolInterface $cache,
        ?ActivityPublisher     $activity = null,
    ) {
        parent::__construct($cache, $activity);
    }

    /**
     * @param M $operation
     */
    public function of(FilesOperationInterface $operation): static
    {
        $progress = clone $this;
        $progress->key = 'files.' . $operation->id;
        $progress->operation = $operation;

        return $progress;
    }

    public function queue(): array
    {
        // The run has the id of its message
        return $this->save(['id' => $this->operation->id, 'status' => 'queued'] + $this->blank());
    }

    protected function site(): ActivitySite
    {
        return $this->operation->site;
    }

    protected function library(): ?array
    {
        return $this->operation->library;
    }

    protected function isInBytes(): bool
    {
        return true;
    }

    protected function canStop(): bool
    {
        return true;
    }

    /**
     * The address of a folder, as in assets/components/file-manager/address.js: Caddy answers 404 to a path with ".php".
     */
    protected function page(string $folder): string
    {
        $path = rtrim(implode('/', array_map(rawurlencode(...), explode('/', $folder))), '/');

        return $this->operation->address . (stripos($folder, '.php') === false ? '' : '?path=') . $path;
    }
}
