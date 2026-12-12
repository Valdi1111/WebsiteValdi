<?php

namespace App\AnimeBundle\Service\Reorganization;

use App\AnimeBundle\Entity\SeasonFolderOperation;
use App\AnimeBundle\Exception\ReorganizationFileException;
use App\AnimeBundle\Model\Reorganization\PlexmatchPlan;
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
 * not compared: the library is one filesystem, and a disk can get another device number after a reboot. Both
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
 * Nothing runs while the library cannot be read (an unmounted disk leaves an empty mount point): every file would look
 * missing and the folders would be created inside the mount point. The operation stays pending.
 *
 * Must run holding the library guard (with the pending-operation check off).
 */
readonly class SeasonFolderRecovery
{
    public function __construct(
        private LibraryFiles           $files,
        private LibraryScanner         $scanner,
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
        $unreachable = $this->scanner->unreachableReason();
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
        $moves = $operation->getMoves();

        // The targets need their folders (a crash cannot remove them, but a hand can)
        foreach ($operation->getCreatedFolders() as $folder) {
            $this->attempt($problems, function () use ($folder, $operation): void {
                if (!$this->files->isDirectory($folder)) {
                    $this->files->createFolder($folder);
                    $this->auditLogger->notice('Season folder operation #{id} recovery: folder {folder} created again', ['id' => $operation->getId(), 'folder' => $folder]);
                }
            });
        }

        foreach ($moves as $move) {
            $this->attempt($problems, function () use ($move): void {
                if ($this->isAt($move, 'target') || $this->isAt($move, 'temp') || !$this->isAt($move, 'source')) {
                    return;
                }
                $this->files->move($move['source_folder'], $move['source_name'], $move['temp_folder'], $move['temp_name']);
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
                if ($this->files->exists($move['target_folder'], $move['target_name'])) {
                    $problems[] = $this->taken($move, 'target', 'temp');
                    return;
                }
                $this->files->move($move['temp_folder'], $move['temp_name'], $move['target_folder'], $move['target_name']);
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
        $moves = $operation->getMoves();

        foreach (array_reverse($moves) as $move) {
            $this->attempt($problems, function () use ($move): void {
                if (!$this->isAt($move, 'target')) {
                    return;
                }
                if ($this->isAt($move, 'temp')) {
                    $this->removeExtraName($move, 'target');
                } else {
                    $this->files->move($move['target_folder'], $move['target_name'], $move['temp_folder'], $move['temp_name']);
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
                if ($this->files->exists($move['source_folder'], $move['source_name'])) {
                    $problems[] = $this->taken($move, 'source', 'temp');
                    return;
                }
                $this->files->move($move['temp_folder'], $move['temp_name'], $move['source_folder'], $move['source_name']);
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
        // Folders the operation really created: their recorded inode is still theirs
        $own = array_values(array_filter($operation->getCreatedFolders(), function (string $folder) use ($operation): bool {
            $ino = $operation->getCreatedFolderInode($folder);

            return $ino !== null && $this->files->folderInode($folder) === $ino;
        }));

        $plexmatch = $operation->getCreatedPlexmatch();
        if ($plexmatch !== null && in_array($plexmatch['folder'], $own, true)) {
            $content = $this->files->read($plexmatch['folder'], PlexmatchPlan::FILE_NAME);
            if ($content !== null && $content === $plexmatch['content']) {
                try {
                    $this->files->unlink($plexmatch['folder'], PlexmatchPlan::FILE_NAME);
                    $this->auditLogger->notice('Season folder operation #{id} undone: {folder}/.plexmatch removed', ['id' => $operation->getId(), 'folder' => $plexmatch['folder']]);
                } catch (ReorganizationFileException $e) {
                    $warnings[] = $e->getMessage();
                }
            } elseif ($content !== null) {
                $warnings[] = sprintf('%s/%s was changed after the operation wrote it: it was left.', $plexmatch['folder'], PlexmatchPlan::FILE_NAME);
            }
        }

        foreach (array_reverse($own) as $folder) {
            $left = $this->files->removeEmptyFolder($folder);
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
        $stat = $this->files->stat($move[$where . '_folder'], $move[$where . '_name']);
        if (($stat['nlink'] ?? 1) > 1) {
            $this->files->unlink($move[$where . '_folder'], $move[$where . '_name']);
        }
    }

    /**
     * @param array<string, mixed> $move
     */
    private function isAt(array $move, string $where): bool
    {
        $stat = $this->files->stat($move[$where . '_folder'], $move[$where . '_name']);

        return $stat !== null && $stat['ino'] === $move['ino'] && $stat['size'] === $move['size'];
    }

    /**
     * @param array<string, mixed> $move
     */
    private function taken(array $move, string $name, string $from): string
    {
        return sprintf('%s/%s is taken by another file: %s/%s was left there.', $move[$name . '_folder'], $move[$name . '_name'], $move[$from . '_folder'], $move[$from . '_name']);
    }

    /**
     * @param array<string, mixed> $move
     */
    private function missing(array $move): string
    {
        return sprintf('%s/%s (download #%d) was not found under its source, temporary or target name: its record points to a missing file.', $move['source_folder'], $move['source_name'], $move['download_id']);
    }
}
