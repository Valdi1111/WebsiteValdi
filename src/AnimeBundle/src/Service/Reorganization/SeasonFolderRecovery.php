<?php

namespace App\AnimeBundle\Service\Reorganization;

use App\AnimeBundle\Entity\SeasonFolderOperation;
use App\AnimeBundle\Exception\ReorganizationFileException;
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
 * Must run holding the library guard (with the pending-operation check off).
 */
readonly class SeasonFolderRecovery
{
    public function __construct(
        private LibraryFiles           $files,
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

        return $problems;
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
