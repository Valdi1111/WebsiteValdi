<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\Library;
use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Activity\ActivityPublisher;
use App\CoreBundle\Service\Activity\OperationProgress;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * What the operations of the books have in common: where their states are, and how the panel shows them.
 *
 * @template T of array{id: string, status: 'queued'|'running'|'completed'|'failed', queued_at: string, started_at: ?string, ended_at: ?string}
 *
 * @extends OperationProgress<T>
 *
 * @phpstan-import-type Group from \App\CoreBundle\Service\Activity\ActivityLog
 */
abstract class BooksOperationProgress extends OperationProgress
{
    /** @var array{id: int, name: string}|null */
    private ?array $library = null;

    public function __construct(
        #[Target('books.operations.cache')]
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
        $progress->library = ['id' => (int) $library->getId(), 'name' => (string) $library->getName()];

        return $progress;
    }

    protected function site(): ActivitySite
    {
        return ActivitySite::Books;
    }

    protected function library(): ?array
    {
        return $this->library;
    }

    /**
     * @param list<array{path: string, library_id: ?int, shelf_id: ?int, error: string}> $errors each with the page of the
     *        shelf of the book, unless it is in no library
     *
     * @return Group
     */
    protected static function errors(array $errors): array
    {
        return ['title' => 'Errors', 'items' => array_map(static fn (array $error): array => [
            'text' => $error['path'] . ': ' . $error['error'],
            'link' => $error['library_id'] === null ? null : self::shelvesPath($error['library_id']) . '/' . ($error['shelf_id'] ?? 'none'),
        ], $errors)];
    }

    /**
     * @param list<array{id: int, name: string}> $shelves of the library, each with a link to its page
     *
     * @return Group
     */
    protected function shelves(string $title, array $shelves): array
    {
        $path = self::shelvesPath($this->library()['id']);

        return ['title' => $title, 'items' => array_map(static fn (array $shelf): array => [
            'text' => $shelf['name'],
            'link' => $path . '/' . $shelf['id'],
        ], $shelves)];
    }

    /**
     * The address of the shelves of a library, as in assets/components/libraries/libraryPaths.js.
     */
    protected static function shelvesPath(int $library): string
    {
        return "/libraries/$library/shelves";
    }
}
