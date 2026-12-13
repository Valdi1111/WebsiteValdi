<?php

namespace App\AnimeBundle\Model\Library;

/**
 * One download in the library check report, with its problems and what was found for it.
 */
class LibraryCheckEntry
{
    /** @var list<array{class: LibraryIssueClass, message: string}> */
    private array $issues = [];
    /** @var array{library: string, folder: string, file: ?string, episode: string}|null */
    private ?array $expected = null;
    /** @var list<LibraryCandidate> */
    private array $candidates = [];
    /** @var list<int> */
    private array $duplicateOf = [];
    /** @var array{library: string, folder: string, file: string, association: string}|null */
    private ?array $blocking = null;

    public function __construct(
        public readonly LibraryRecord     $record,
        public readonly LibraryFileStatus $fileStatus,
        public readonly bool              $folderExists,
    ) {
    }

    public function addIssue(LibraryIssueClass $class, string $message): static
    {
        foreach ($this->issues as $issue) {
            if ($issue['class'] === $class) {
                return $this;
            }
        }
        $this->issues[] = ['class' => $class, 'message' => $message];

        return $this;
    }

    public function hasIssues(): bool
    {
        return $this->issues !== [];
    }

    public function hasIssue(LibraryIssueClass $class): bool
    {
        return in_array($class, $this->classes(), true);
    }

    /**
     * @return list<LibraryIssueClass>
     */
    public function classes(): array
    {
        return array_column($this->issues, 'class');
    }

    /**
     * @param array{library: string, folder: string, file: ?string, episode: string}|null $expected
     */
    public function setExpected(?array $expected): static
    {
        $this->expected = $expected;

        return $this;
    }

    /**
     * @param list<LibraryCandidate> $candidates
     */
    public function setCandidates(array $candidates): static
    {
        $this->candidates = $candidates;

        return $this;
    }

    /**
     * @return list<LibraryCandidate>
     */
    public function getCandidates(): array
    {
        return $this->candidates;
    }

    /**
     * @param list<int> $ids
     */
    public function setDuplicateOf(array $ids): static
    {
        $this->duplicateOf = $ids;

        return $this;
    }

    /**
     * @param array{library: string, folder: string, file: string, association: string} $blocking
     */
    public function setBlocking(array $blocking): static
    {
        $this->blocking = $blocking;

        return $this;
    }

    public function toArray(): array
    {
        return [
            'id' => $this->record->id,
            'state' => $this->record->state->value,
            'provider' => $this->record->provider,
            'library' => $this->record->library->value,
            'folder' => $this->record->folder,
            'file' => $this->record->file,
            'episode' => $this->record->episode,
            'original_episode' => $this->record->originalEpisode,
            'original_file' => $this->record->originalFile,
            'removed_at' => $this->record->removedAt?->format(\DATE_ATOM),
            'file_status' => $this->fileStatus->value,
            'folder_exists' => $this->folderExists,
            'issues' => array_map(static fn(array $issue): array => ['class' => $issue['class']->value, 'message' => $issue['message']], $this->issues),
            'expected' => $this->expected,
            'candidates' => array_map(static fn(LibraryCandidate $candidate): array => $candidate->toArray(), $this->candidates),
            'duplicate_of' => $this->duplicateOf,
            'blocking' => $this->blocking,
        ];
    }
}
