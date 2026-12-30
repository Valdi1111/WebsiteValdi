<?php

namespace App\MangaBundle\Service\Relink;

use App\MangaBundle\Entity\Part;
use App\MangaBundle\Entity\Progress;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Repository\ProgressRepository;
use App\MangaBundle\Service\PartCache;
use App\MangaBundle\Service\RowRemover;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Gives the row of a part whose file is gone to the file that took its place, so what hangs on the row stays: the
 * progress of the users, the corrections, the metadata.
 */
class Relinker
{
    public function __construct(
        private readonly ProgressRepository     $progressRepository,
        private readonly RelinkedMetadata       $metadata,
        private readonly RowRemover             $rowRemover,
        private readonly PartCache              $cache,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * The parts of a series that changed format on the disk ("Chapter 1" is now "Chapter 1.cbz"), when only one file can
     * be the new one. Their rows still say what the old file held: the caller reads the new one.
     *
     * @param array<string, Part>                              $parts every row of the series, by path
     * @param list<Part>                                       $gone  the ones whose file is not there
     * @param array<string, array{type: PartType, pages: int}> $files the parts on the disk, by path
     *
     * @return array<string, Part> the rows, by the path they have now
     */
    public function followFormats(array $parts, array $gone, array $files): array
    {
        $paths = [];
        foreach ($files as $path => $file) {
            $paths[$file['type']->stem((string) $path)][] = (string) $path;
        }
        // Of two old formats the one that was there until now goes on, else the newest. A later scan does the other one
        usort($gone, static fn (Part $a, Part $b): int => [$b->isPresent(), $b->getId()] <=> [$a->isPresent(), $a->getId()]);

        $moved = $pairs = [];
        foreach ($gone as $part) {
            $stem = $part->getType()->stem($part->getPath());
            $path = $paths[$stem][0] ?? null;
            if ($path === null || count($paths[$stem]) > 1) {
                continue;
            }
            unset($paths[$stem], $parts[$part->getPath()]);
            $target = $parts[$path] ?? null;
            if ($target !== null) {
                $pairs[$path] = [$part, $target];
                continue;
            }
            $parts[$path] = $moved[$path] = $part->relink($path, $files[$path]['type']);
        }
        // Not with "...": it numbers again the paths that look like a number
        $moved = array_replace($moved, array_combine(array_keys($pairs), $this->merge(array_values($pairs), true)));
        foreach ($moved === [] ? [] : $this->progressRepository->findBy(['part' => array_values($moved)]) as $row) {
            $row->limitTo($files[$row->getPart()->getPath()]['pages']);
        }

        return array_replace($parts, $moved);
    }

    /**
     * Makes one row of two: the one of a part that is gone, and the one of the file that takes its place. Where a user
     * has a progress in both, the one in the file that is there counts. What an admin corrected in either of them stays
     * (RelinkedMetadata). It flushes.
     *
     * @param list<array{Part, Part}> $pairs    the part that is gone, and the other one
     * @param bool                    $sameName the kind and the number of the part that is gone stay, also when no admin
     *                                          chose them: only the format changed
     *
     * @return list<Part> the rows that stay, in the same order: the ones of the parts that are gone, unless only the
     *                    other one was corrected
     */
    public function merge(array $pairs, bool $sameName): array
    {
        if ($pairs === []) {
            return [];
        }
        $progress = [];
        foreach ($this->progressRepository->findBy(['part' => array_merge(...$pairs)]) as $row) {
            $progress[$row->getPart()->getId()][] = $row;
        }

        $metadata = $this->metadata->ofParts(array_merge(...$pairs));
        $isCorrected = static fn (Part $part): bool => $part->getLockedFields() !== [] || ($metadata[$part->getId()] ?? null)?->isCorrected();

        $merged = [];
        foreach ($pairs as [$gone, $target]) {
            [$kept, $dropped] = !$isCorrected($gone) && $isCorrected($target) ? [$target, $gone] : [$gone, $target];
            $this->mergeCorrections($gone, $target, $kept, $sameName);
            $own = $progress[$kept->getId()] ?? [];
            foreach ($progress[$dropped->getId()] ?? [] as $row) {
                $same = array_find($own, static fn (Progress $other): bool => $other->getUser() === $row->getUser());
                if ($same === null) {
                    $own[] = $same = new Progress($kept, $row->getUser())->copyFrom($row);
                    $this->entityManager->persist($same);
                } elseif ($dropped === $target) {
                    $same->copyFrom($row);
                }
                // Not left to the foreign key: Doctrine refuses to go on with a progress whose part it has deleted
                $this->entityManager->remove($row);
            }
            foreach ($own as $row) {
                $row->limitTo($target->getPageCount());
            }
            $this->metadata->keepPart($kept, $metadata[$kept->getId()] ?? null, $metadata[$dropped->getId()] ?? null);
            $this->rowRemover->removeParts([$dropped]);
            $merged[] = $kept;
        }
        // Two parts of a series cannot have the same path, and Doctrine would write the new one before it deletes the other
        $this->entityManager->flush();

        foreach ($pairs as $i => [, $target]) {
            $kept = $merged[$i]->relink($target->getPath(), $target->getType())
                ->setContent($target->getPageCount(), $target->getSize(), $target->getModified(), $target->getError())
                ->setState($target->getState());
            $this->cache->forget([(int) $kept->getId()]);
        }
        $this->entityManager->flush();

        return $merged;
    }

    private function mergeCorrections(Part $gone, Part $target, Part $kept, bool $sameName): void
    {
        $from = static fn (string $field): Part => $gone->isLocked($field) || ($sameName && !$target->isLocked($field)) ? $gone : $target;
        $kind = $from('kind')->getKind();
        $number = $from('number')->getNumber();
        $locked = array_filter(['kind', 'number'], static fn (string $field): bool => $gone->isLocked($field) || $target->isLocked($field));

        $kept->setKind($kind)
            ->setNumber($number)
            ->setFixedPosition($gone->getFixedPosition() ?? $target->getFixedPosition())
            ->setCounted($gone->isCounted() && $target->isCounted())
            ->setLockedFields([...$kept->getLockedFields(), ...$locked]);
    }
}
