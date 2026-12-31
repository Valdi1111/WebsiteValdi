<?php

namespace App\AnimeBundle\Service\Reorganization;

use App\AnimeBundle\Entity\SeasonFolderOperation;
use App\AnimeBundle\Exception\ReorganizationFileException;
use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\Reorganization\PlexmatchPlan;
use App\AnimeBundle\Service\Library\LibraryRoots;
use App\AnimeBundle\Service\Library\LibraryScanner;
use App\AnimeBundle\Model\Reorganization\SeasonFolderOperationState;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;

/**
 * Puts the files of an interrupted season folder operation where the database says they belong
 * (see the bundle README, "Journal and recovery").
 *
 * The direction comes from the journal state, which is saved in the same transaction as the records:
 * - "db_saved": the records point to the targets, so the operation is completed;
 * - "prepared": the records still point to the sources, so the operation is undone.
 *
 * Each file is found by its inode (and size) wherever it is: source, temporary or target name. The device number is
 * not compared: a disk can get another device number after a reboot. The two libraries (series and films) must be on
 * one filesystem for an operation that moved files between them (checked again now, LibraryRoots::sameFilesystem()):
 * an inode identifies a file only within one filesystem, and a move is link() + unlink(). The source of each move is
 * in its own library (source_library); the temporary and target names, the folders created and the .plexmatch are in
 * the library of the operation. Both
 * directions work in two passes through the temporary names, so chains (a file moving onto the name another file is
 * leaving) unwind whatever their state, and a crash between link() and unlink() (one file under two names) is
 * handled. Nothing is ever overwritten: a name taken by another file is a problem, and the operation stays pending.
 * A file found under none of its names (deleted by hand meanwhile) is only a warning: its record points to a
 * missing file either way.
 *
 * Folders created by the operation: completing it creates again the ones that are missing (the moves need them);
 * undoing it removes them, deepest first, after the files went back, together with the ".plexmatch" it wrote in a new
 * series folder (only while its content is the one written). Only a folder that still has the inode the operation
 * recorded after creating it is removed: never one it did not create. A folder that is not empty is left, with a
 * warning.
 *
 * Nothing runs while a library of the operation cannot be read (an unmounted disk leaves an empty mount point): every
 * file would look missing and the folders would be created inside the mount point. The operation stays pending.
 *
 * Must run holding the library guard (with the pending-operation check off).
 */
readonly class SeasonFolderRecovery
{
    public function __construct(
        private LibraryFiles           $files,
        private LibraryScanner         $scanner,
        private LibraryRoots           $roots,
        private EntityManagerInterface $entityManager,
        #[Target('anime.library')]
        private LoggerInterface        $auditLogger,
    ) {
    }

    /**
     * @return list<string> problems left (empty when the operation was completed or undone)
     */
    public function recover(SeasonFolderOperation $operation): array
    {
        // The series library always: it catches an unmounted disk, which an empty films library does not
        $libraries = [Library::series, $operation->getLibrary()];
        $crosses = false;
        foreach ($operation->getMoves() as $move) {
            $libraries[] = SeasonFolderOperation::sourceLibraryOf($move);
            $crosses = $crosses || SeasonFolderOperation::sourceLibraryOf($move) !== $operation->getLibrary();
        }
        $unreachable = $this->scanner->firstUnreachableReason($libraries);
        if ($unreachable === null && $crosses && $this->roots->sameFilesystem() !== true) {
            $unreachable = 'The series library and the films library are not on the same disk now: the files of this operation cannot be moved between them.';
        }
        if ($unreachable !== null) {
            $problem = $unreachable . ' The recovery did nothing: run it again once the library is back.';
            $operation->setError($problem);
            $this->entityManager->flush();
            $this->auditLogger->warning('Season folder operation #{id} recovery skipped: {reason}', ['id' => $operation->getId(), 'reason' => $unreachable]);

            return [$problem];
        }

        $forward = $operation->getState() === SeasonFolderOperationState::db_saved;
        $warnings = [];
        $problems = $forward ? $this->complete($operation, $warnings) : $this->undo($operation, $warnings);

        $notes = $problems === [] ? $warnings : [...$problems, ...$warnings];
        $operation->setError($notes === [] ? $operation->getError() : implode("\n", $notes));
        if ($problems === []) {
            $operation->setState($forward ? SeasonFolderOperationState::done : SeasonFolderOperationState::rolled_back)
                ->setFinished(new \DateTime());
        }
        $this->entityManager->flush();

        $this->auditLogger->notice('Season folder operation #{id} recovery: {result}', [
            'id' => $operation->getId(),
            'result' => $problems === [] ? $operation->getState()->value : 'problems left',
            'problems' => $problems,
            'warnings' => $warnings,
        ]);

        return $problems;
    }

    /**
     * Give up a pending operation whose problems the recovery cannot solve (after the user checked the files).
     */
    public function abandon(SeasonFolderOperation $operation, string $reason): void
    {
        $operation->setState(SeasonFolderOperationState::abandoned)
            ->setFinished(new \DateTime())
            ->setError(trim(($operation->getError() ?? '') . "\nAbandoned: " . $reason));
        $this->entityManager->flush();

        $this->auditLogger->warning('Season folder operation #{id} abandoned: {reason}', ['id' => $operation->getId(), 'reason' => $reason]);
    }

    /**
     * Every file to its target name: first every file still at its source goes to its temporary name, then every
     * temporary name becomes the target.
     *
     * @param list<string> $warnings
     * @return list<string>
     */
    public function complete(SeasonFolderOperation $operation, array &$warnings = []): array
    {
        $problems = [];
        $moves = $this->movesOf($operation);
        $library = $operation->getLibrary();

        // The targets need their folders (a crash cannot remove them, but a hand can)
        foreach ($operation->getCreatedFolders() as $folder) {
            $this->attempt($problems, function () use ($folder, $operation, $library): void {
                if (!$this->files->isDirectory($library, $folder)) {
                    $this->files->createFolder($library, $folder);
                    $this->auditLogger->notice('Season folder operation #{id} recovery: folder {folder} created again', ['id' => $operation->getId(), 'folder' => $folder]);
                }
            });
        }

        foreach ($moves as $move) {
            $this->attempt($problems, function () use ($move): void {
                if ($this->isAt($move, 'target') || $this->isAt($move, 'temp') || !$this->isAt($move, 'source')) {
                    return;
                }
                $this->moveBetween($move, 'source', 'temp');
            });
        }

        foreach ($moves as $move) {
            $this->attempt($problems, function () use ($move, &$problems, &$warnings): void {
                $atTarget = $this->isAt($move, 'target');
                if ($atTarget) {
                    // Extra names of the same file left by a crash between link() and unlink()
                    $this->removeExtraName($move, 'temp');
                    $this->removeExtraName($move, 'source');
                    return;
                }
                if (!$this->isAt($move, 'temp')) {
                    $warnings[] = $this->missing($move);
                    return;
                }
                if ($this->existsAt($move, 'target')) {
                    $problems[] = $this->taken($move, 'target', 'temp');
                    return;
                }
                $this->moveBetween($move, 'temp', 'target');
                $this->removeExtraName($move, 'source');
            });
        }

        return $problems;
    }

    /**
     * Every file back to its source name. Two passes: first every file leaves its target name (to its temporary
     * name), then every file goes back to its source: in a chain, a source name is free only once the file that
     * took it has left.
     *
     * @param list<string> $warnings
     * @return list<string>
     */
    public function undo(SeasonFolderOperation $operation, array &$warnings = []): array
    {
        $problems = [];
        $moves = $this->movesOf($operation);

        foreach (array_reverse($moves) as $move) {
            $this->attempt($problems, function () use ($move): void {
                if (!$this->isAt($move, 'target')) {
                    return;
                }
                if ($this->isAt($move, 'temp')) {
                    $this->removeExtraName($move, 'target');
                } else {
                    $this->moveBetween($move, 'target', 'temp');
                }
            });
        }

        foreach ($moves as $move) {
            $this->attempt($problems, function () use ($move, &$problems, &$warnings): void {
                $atSource = $this->isAt($move, 'source');
                if (!$this->isAt($move, 'temp')) {
                    if (!$atSource) {
                        $warnings[] = $this->missing($move);
                    }
                    return;
                }
                if ($atSource) {
                    $this->removeExtraName($move, 'temp');
                    return;
                }
                if ($this->existsAt($move, 'source')) {
                    $problems[] = $this->taken($move, 'source', 'temp');
                    return;
                }
                $this->moveBetween($move, 'temp', 'source');
            });
        }

        $this->removeCreated($operation, $warnings);

        return $problems;
    }

    /**
     * Remove what the undone operation created, when it is still as the operation left it: the ".plexmatch" written
     * in a new series folder, then the new folders, deepest first. Never an error: whatever is left gets a warning.
     *
     * @param list<string> $warnings
     */
    private function removeCreated(SeasonFolderOperation $operation, array &$warnings): void
    {
        $library = $operation->getLibrary();
        // Folders the operation really created: their recorded inode is still theirs
        $own = array_values(array_filter($operation->getCreatedFolders(), function (string $folder) use ($operation, $library): bool {
            $ino = $operation->getCreatedFolderInode($folder);

            return $ino !== null && $this->files->folderInode($library, $folder) === $ino;
        }));

        $plexmatch = $operation->getCreatedPlexmatch();
        if ($plexmatch !== null && in_array($plexmatch['folder'], $own, true)) {
            $content = $this->files->read($library, $plexmatch['folder'], PlexmatchPlan::FILE_NAME);
            if ($content !== null && $content === $plexmatch['content']) {
                try {
                    $this->files->unlink($library, $plexmatch['folder'], PlexmatchPlan::FILE_NAME);
                    $this->auditLogger->notice('Season folder operation #{id} undone: {folder}/.plexmatch removed', ['id' => $operation->getId(), 'folder' => $plexmatch['folder']]);
                } catch (ReorganizationFileException $e) {
                    $warnings[] = $e->getMessage();
                }
            } elseif ($content !== null) {
                $warnings[] = sprintf('%s/%s was changed after the operation wrote it: it was left.', $plexmatch['folder'], PlexmatchPlan::FILE_NAME);
            }
        }

        foreach (array_reverse($own) as $folder) {
            $left = $this->files->removeEmptyFolder($library, $folder);
            if ($left !== null) {
                $warnings[] = $left;
            } else {
                $this->auditLogger->notice('Season folder operation #{id} undone: folder {folder} removed', ['id' => $operation->getId(), 'folder' => $folder]);
            }
        }
    }

    /**
     * @param list<string> $problems
     */
    private function attempt(array &$problems, callable $step): void
    {
        try {
            $step();
        } catch (ReorganizationFileException $e) {
            $problems[] = $e->getMessage();
        }
    }

    /**
     * Remove $where only when it is a second name of the file (link count above 1): never the last copy.
     *
     * @param array<string, mixed> $move
     */
    private function removeExtraName(array $move, string $where): void
    {
        if (!$this->isAt($move, $where)) {
            return;
        }
        $stat = $this->files->stat($move[$where . '_library'], $move[$where . '_folder'], $move[$where . '_name']);
        if (($stat['nlink'] ?? 1) > 1) {
            $this->files->unlink($move[$where . '_library'], $move[$where . '_folder'], $move[$where . '_name']);
        }
    }

    /**
     * The moves of the journal, each with the library of its source, temporary and target names.
     *
     * @return list<array<string, mixed>>
     */
    private function movesOf(SeasonFolderOperation $operation): array
    {
        return array_map(static fn(array $move): array => [
            ...$move,
            'source_library' => SeasonFolderOperation::sourceLibraryOf($move),
            'temp_library' => $operation->getLibrary(),
            'target_library' => $operation->getLibrary(),
        ], $operation->getMoves());
    }

    /**
     * @param array<string, mixed> $move
     * @throws ReorganizationFileException
     */
    private function moveBetween(array $move, string $from, string $to): void
    {
        $this->files->move($move[$from . '_library'], $move[$from . '_folder'], $move[$from . '_name'], $move[$to . '_library'], $move[$to . '_folder'], $move[$to . '_name']);
    }

    /**
     * @param array<string, mixed> $move
     */
    private function existsAt(array $move, string $where): bool
    {
        return $this->files->exists($move[$where . '_library'], $move[$where . '_folder'], $move[$where . '_name']);
    }

    /**
     * @param array<string, mixed> $move
     */
    private function isAt(array $move, string $where): bool
    {
        $stat = $this->files->stat($move[$where . '_library'], $move[$where . '_folder'], $move[$where . '_name']);

        return $stat !== null && $stat['ino'] === $move['ino'] && $stat['size'] === $move['size'];
    }

    /**
     * @param array<string, mixed> $move
     */
    private function taken(array $move, string $name, string $from): string
    {
        return sprintf('%s is taken by another file: %s was left there.', self::path($move, $name), self::path($move, $from));
    }

    /**
     * @param array<string, mixed> $move
     */
    private function missing(array $move): string
    {
        if ($move['download_id'] === null) {
            return sprintf('%s (a file without record) was not found under its source, temporary or target name.', self::path($move, 'source'));
        }

        return sprintf('%s (download #%d) was not found under its source, temporary or target name: its record points to a missing file.', self::path($move, 'source'), $move['download_id']);
    }

    /**
     * @param array<string, mixed> $move
     */
    private static function path(array $move, string $where): string
    {
        /** @var Library $library */
        $library = $move[$where . '_library'];

        return $library->display($move[$where . '_folder'], $move[$where . '_name']);
    }
}
