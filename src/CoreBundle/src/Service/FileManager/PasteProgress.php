<?php

namespace App\CoreBundle\Service\FileManager;

use App\CoreBundle\Message\FileManager\PasteFilesMessage;
use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Activity\ActivityPublisher;
use App\CoreBundle\Service\Activity\OperationProgress;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * How far a "Paste" of the worker is, in bytes. Each one has a state of its own, so two of them wait one behind the
 * other: of() gives the one to read and write, the service itself is of none.
 *
 * @phpstan-type Paste array{id: string, status: 'queued'|'running'|'completed'|'failed'|'stopped', queued_at: string, started_at: ?string, ended_at: ?string, processed: int, total: int, pasted: int, errors: list<array{file: string, error: string}>, error: ?string}
 *
 * @extends OperationProgress<Paste>
 */
class PasteProgress extends OperationProgress
{
    private PasteFilesMessage $paste;

    public function __construct(
        // Not a pool of its own: nobody but the panel and the worker needs it
        #[Target('core.activity.cache')]
        CacheItemPoolInterface $cache,
        ?ActivityPublisher     $activity = null,
    ) {
        parent::__construct($cache, $activity);
    }

    public function of(PasteFilesMessage $paste): static
    {
        $progress = clone $this;
        $progress->key = 'files.' . $paste->id;
        $progress->paste = $paste;

        return $progress;
    }

    public function queue(): array
    {
        // The run has the id of its message
        return $this->save(['id' => $this->paste->id, 'status' => 'queued'] + $this->blank());
    }

    protected function blank(): array
    {
        return ['processed' => 0, 'total' => array_sum($this->paste->files), 'pasted' => 0, 'errors' => [], 'error' => null];
    }

    protected function site(): ActivitySite
    {
        return $this->paste->site;
    }

    protected function title(): string
    {
        $count = count($this->paste->files);

        return sprintf('%s %d %s', $this->paste->move ? 'Move' : 'Copy', $count, $count === 1 ? 'file' : 'files');
    }

    protected function library(): ?array
    {
        return $this->paste->library;
    }

    protected function link(): string
    {
        return $this->page($this->paste->to);
    }

    protected function pages(): array
    {
        $folders = $this->paste->move ? array_map(dirname(...), array_keys($this->paste->files)) : [];

        return array_values(array_unique([$this->link(), ...array_map($this->page(...), $folders)]));
    }

    protected function isInBytes(): bool
    {
        return true;
    }

    protected function canStop(): bool
    {
        return true;
    }

    protected function result(array $run): ?string
    {
        $count = count($this->paste->files);

        return $run['pasted'] === $count ? null : sprintf('%d of %d %s', $run['pasted'], $count, $this->paste->move ? 'moved' : 'copied');
    }

    protected function details(array $run): array
    {
        return [['title' => 'Errors', 'items' => array_map(static fn (array $error): array => ['text' => $error['file'] . ': ' . $error['error'], 'link' => null], $run['errors'])]];
    }

    /**
     * The address of a folder, as in assets/components/file-manager/address.js: Caddy answers 404 to a path with ".php".
     */
    private function page(string $folder): string
    {
        $path = rtrim(implode('/', array_map(rawurlencode(...), explode('/', $folder))), '/');

        return $this->paste->address . (stripos($folder, '.php') === false ? '' : '?path=') . $path;
    }
}
