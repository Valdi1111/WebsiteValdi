<?php

namespace App\MangaBundle\Service\Items;

use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Series;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Model\ItemSelection;
use App\MangaBundle\Service\Ignore\IgnoreEditor;
use App\MangaBundle\Service\MangaScanner;
use App\MangaBundle\Service\ScanProgress;

/**
 * "Ignore" and "Restore" of the admins. The rows of what is ignored stay, with the progress of the users.
 */
class ItemIgnorer
{
    public function __construct(
        private readonly ItemDisk     $disk,
        private readonly IgnoreEditor $editor,
        private readonly MangaScanner $scanner,
        private readonly ScanProgress $scanProgress,
    ) {
    }

    /**
     * What is no longer on the disk is left out: there is nothing to ignore.
     *
     * @return array{series: int, parts: int} how many are ignored now
     *
     * @throws MangaException for something that changed since the last scan, among the others: nothing is ignored then
     */
    public function ignore(ItemSelection $items): array
    {
        $this->scanProgress->assertNoScan($items->library);
        $root = $this->disk->open($items->library);
        $isThere = fn (Series|Part $item): bool => $this->disk->isThere($root, $item);
        $items = new ItemSelection($items->library, array_values(array_filter($items->series, $isThere)), array_values(array_filter($items->parts, $isThere)));
        $all = [...$items->series, ...$items->parts];
        $changed = array_values(array_filter($all, fn (Series|Part $item): bool => !$this->disk->isTheSame($root, $item)));
        if ($changed !== []) {
            throw MangaException::unreadable(ItemSelection::names($changed) . ' changed on the disk since the last scan: scan the library first.');
        }

        $this->editor->ignore($items->library, array_map(ItemSelection::pathOf(...), $all));
        $this->scanner->refresh($items->library, $items->folders());

        return ['series' => count($items->series), 'parts' => count($items->parts)];
    }

    /**
     * @param list<string> $paths see IgnoredItems
     *
     * @return int how many are no longer ignored
     *
     * @throws MangaException
     */
    public function restore(Library $library, array $paths): int
    {
        $this->scanProgress->assertNoScan($library);
        $this->disk->open($library);
        $restored = $this->editor->restore($library, $paths);
        $this->scanner->refresh($library, array_map(static fn (string $path): string => explode('/', $path)[0], $restored));

        return count($restored);
    }
}
