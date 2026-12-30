<?php

namespace App\MangaBundle\Service;

use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Activity\ActivityPublisher;
use App\CoreBundle\Service\Activity\OperationProgress;
use App\MangaBundle\Entity\Library;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * What the operations of the manga have in common: where their states are, and how the panel shows them.
 *
 * @template T of array{id: string, status: 'queued'|'running'|'completed'|'failed', queued_at: string, started_at: ?string, ended_at: ?string}
 *
 * @extends OperationProgress<T>
 *
 * @phpstan-import-type Group from \App\CoreBundle\Service\Activity\ActivityLog
 */
abstract class MangaOperationProgress extends OperationProgress
{
    /** @var array{id: int, name: string}|null */
    private ?array $library = null;

    public function __construct(
        #[Target('manga.scan.cache')]
        CacheItemPoolInterface $cache,
        ?ActivityPublisher     $activity = null,
    ) {
        parent::__construct($cache, $activity);
    }

    /**
     * The state of the operation for one library.
     */
    protected function ofLibrary(string $operation, Library $library): static
    {
        $progress = clone $this;
        $progress->key = $operation . '.' . $library->getId();
        $progress->library = ['id' => (int) $library->getId(), 'name' => $library->getName()];

        return $progress;
    }

    protected function site(): ActivitySite
    {
        return ActivitySite::Manga;
    }

    protected function library(): ?array
    {
        return $this->library;
    }

    protected function link(): ?string
    {
        return $this->library === null ? null : self::libraryPath($this->library['id']);
    }

    /**
     * @param list<array{series: string, part: ?string, error: string}> $errors
     *
     * @return Group
     */
    protected static function errors(array $errors): array
    {
        return ['title' => 'Errors', 'items' => array_map(static fn (array $error): array => [
            'text' => implode('/', array_filter([$error['series'], $error['part']], static fn (?string $name): bool => $name !== null && $name !== '')) . ': ' . $error['error'],
            'link' => null,
        ], $errors)];
    }

    /**
     * @param list<array{id: int, library_id: int, title: string}> $series each with a link to its page
     *
     * @return Group
     */
    protected static function series(string $title, array $series): array
    {
        return ['title' => $title, 'items' => array_map(static fn (array $item): array => [
            'text' => $item['title'],
            'link' => self::libraryPath($item['library_id']) . '/series/' . $item['id'],
        ], $series)];
    }

    /**
     * The address of a page, as in assets/utils/paths.js.
     */
    private static function libraryPath(int $id): string
    {
        return "/libraries/$id";
    }
}
