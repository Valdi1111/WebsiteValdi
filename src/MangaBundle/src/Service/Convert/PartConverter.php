<?php

namespace App\MangaBundle\Service\Convert;

use App\CoreBundle\Exception\LibraryConflictException;
use App\MangaBundle\Entity\Library;
use App\MangaBundle\Entity\Part;
use App\MangaBundle\Exception\MangaException;
use App\MangaBundle\Message\ConvertPartsMessage;
use App\MangaBundle\Model\ItemSelection;
use App\MangaBundle\Model\PartType;
use App\MangaBundle\Repository\PartRepository;
use App\MangaBundle\Service\MangaFolder;
use App\MangaBundle\Service\MangaScanner;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * "Convert to CBZ" of the admins: the .cbr parts of a library, one after the other on the operations_async worker. The row of a
 * part goes on with the .cbz.
 *
 * @phpstan-import-type Conversion from ConversionProgress
 */
class PartConverter
{
    public function __construct(
        private readonly CbrConverter           $converter,
        private readonly RarExtractor           $extractor,
        private readonly ConversionProgress     $progress,
        private readonly MangaFolder            $folder,
        private readonly MangaScanner           $scanner,
        private readonly PartRepository         $partRepository,
        private readonly EntityManagerInterface $entityManager,
        private readonly MessageBusInterface    $bus,
        private readonly LoggerInterface        $logger,
    ) {
    }

    /**
     * Queues a conversion.
     *
     * @param list<Part> $parts the ones that cannot be converted are left out
     *
     * @return Conversion its state
     *
     * @throws MangaException           when there is nothing to convert, or `unrar` is not installed
     * @throws LibraryConflictException while another conversion of the library is waiting or running
     */
    public function start(Library $library, array $parts): array
    {
        $this->folder->getRoot($library);
        $progress = $this->progress->of($library);
        if ($progress->isActive()) {
            throw new LibraryConflictException('A conversion of this library is running: try again when it is over.');
        }
        $ids = array_map(static fn (Part $part): int => (int) $part->getId(), array_values(array_filter($parts, static fn (Part $part): bool => $part->isConvertible())));
        if ($ids === []) {
            throw MangaException::unreadable('There is nothing to convert: only a .cbr that is a RAR archive needs it.');
        }
        $this->extractor->assertInstalled();

        $conversion = $progress->save(['total' => count($ids)] + $progress->queue());
        $this->bus->dispatch(new ConvertPartsMessage((int) $library->getId(), $conversion['id'], $ids));

        return $conversion;
    }

    /**
     * Converts the first part of a message.
     *
     * @return list<int> the ids of the parts that are left
     */
    public function run(ConvertPartsMessage $message): array
    {
        // The worker lives longer than a message
        $this->entityManager->clear();
        $library = $this->entityManager->find(Library::class, $message->libraryId);
        if ($library === null) {
            return [];
        }
        $progress = $this->progress->of($library);
        $conversion = $progress->get();
        // Its state may have expired while the worker did something else: the parts are converted all the same
        $isKnown = ($conversion['id'] ?? null) === $message->conversionId;
        if ($isKnown) {
            $conversion = $progress->save(['status' => 'running'] + $conversion);
        }

        $left = $message->parts;
        $part = $this->partRepository->find((int) array_shift($left));
        // An admin may have removed or converted it meanwhile
        if ($part !== null && $part->isConvertible() && $part->getSeries()->getLibrary() === $library) {
            $id = $part->getId();
            $error = ['series' => $part->getSeries()->getPath(), 'part' => $part->getName()];
            try {
                $this->convert($library, $part);
            } catch (MangaException $e) {
                $conversion['errors'][] = $error + ['error' => $e->getMessage()];
            } catch (\Throwable $e) {
                // The queue would try this part again and again, and the others would wait
                $this->logger->error('The conversion of the part {part} failed.', ['part' => $id, 'exception' => $e]);
                $conversion['errors'][] = $error + ['error' => 'Its conversion failed: the reason is in the log of the site.'];
            }
        }

        if ($isKnown) {
            ++$conversion['processed'];
            $progress->save(['status' => $left === [] ? 'completed' : 'running'] + $conversion);
        }

        return $left;
    }

    /**
     * @throws MangaException
     */
    private function convert(Library $library, Part $part): void
    {
        $root = $this->folder->getRoot($library);
        $path = ItemSelection::pathOf($part);
        if (!MangaFolder::contains($root, $path)) {
            throw MangaException::notFound('It is no longer in the library: it was moved, renamed or deleted.');
        }
        $folder = $part->getSeries()->getPath();
        $target = substr($this->converter->convert($root . '/' . $path), strlen($root . '/' . $folder) + 1);

        // It took a while: an admin may have changed the row, or removed it
        $ids = [(int) $library->getId(), (int) $part->getId()];
        $this->entityManager->clear();
        $library = $this->entityManager->find(Library::class, $ids[0]);
        $part = $this->partRepository->find($ids[1]);
        if ($library === null) {
            return;
        }
        // Not left to the scan, which cannot tell what became of it when a folder has the same name. With a row at the new
        // path, from a .cbz that was there before, the scan makes one of the two
        if ($part !== null && $this->partRepository->findOneBy(['series' => $part->getSeries(), 'path' => $target]) === null) {
            $part->relink($target, PartType::Archive);
            $this->entityManager->flush();
        }
        $this->scanner->refresh($library, [$folder]);
    }
}
