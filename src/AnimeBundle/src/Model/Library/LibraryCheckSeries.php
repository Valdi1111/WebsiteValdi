<?php

namespace App\AnimeBundle\Model\Library;

/**
 * One series of the library check report: the downloads of one trigger tracker anime (or of one provider anime page,
 * for downloads without trigger tracker), its proposals and notes.
 */
class LibraryCheckSeries
{
    /**
     * Where the missing files of the series were found: {proposal: ?{library, folder, offset, explained, missing},
     * alternatives: list<{library, folder, offset, explained}>}, null when no record has candidates.
     *
     * @var array{proposal: ?array{library: string, folder: string, offset: int, explained: int, missing: int}, alternatives: list<array{library: string, folder: string, offset: int, explained: int}>}|null
     */
    public ?array $relink = null;

    /**
     * The season folder that explains the present files, when it is not the current one:
     * {kind, library, folder, offset, create, files_to_move, records}.
     *
     * @var array{kind: string, library: string, folder: string, offset: int, create: bool, files_to_move: int, records: int}|null
     */
    public ?array $association = null;

    /** @var list<array<string, mixed>> informative notes ({type: "episode_numbers"|"unowned_files", ...}) */
    public array $notes = [];

    /** @var list<LibraryCheckEntry> */
    private array $entries = [];

    /**
     * @param array{library: string, folder: string, offset: int}|null $seasonFolder
     */
    public function __construct(
        public readonly string  $key,
        public readonly ?string $tracker,
        public readonly ?int    $trackerId,
        public readonly ?string $provider,
        public readonly ?string $animePage,
        public readonly string  $title,
        public readonly bool    $inList,
        public readonly ?array  $seasonFolder,
    ) {
    }

    public function addEntry(LibraryCheckEntry $entry): void
    {
        $this->entries[] = $entry;
    }

    /**
     * @return list<LibraryCheckEntry> the entries with at least one issue, ordered by download id
     */
    public function entriesWithIssues(): array
    {
        $entries = array_values(array_filter($this->entries, static fn(LibraryCheckEntry $entry): bool => $entry->hasIssues()));
        usort($entries, static fn(LibraryCheckEntry $a, LibraryCheckEntry $b): int => $a->record->id <=> $b->record->id);

        return $entries;
    }

    /**
     * @return list<LibraryIssueClass> distinct classes of the entries, in the order of LibraryIssueClass
     */
    public function classes(): array
    {
        $found = [];
        foreach ($this->entries as $entry) {
            foreach ($entry->classes() as $class) {
                $found[$class->value] = true;
            }
        }

        return array_values(array_filter(LibraryIssueClass::cases(), static fn(LibraryIssueClass $class): bool => isset($found[$class->value])));
    }

    /**
     * Whether the series has something to show: an issue or a note.
     */
    public function isReported(): bool
    {
        return $this->classes() !== [] || $this->notes !== [];
    }

    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'tracker' => $this->tracker,
            'tracker_id' => $this->trackerId,
            'provider' => $this->provider,
            'anime_page' => $this->animePage,
            'title' => $this->title,
            'in_list' => $this->inList,
            'season_folder' => $this->seasonFolder,
            'classes' => array_map(static fn(LibraryIssueClass $class): string => $class->value, $this->classes()),
            'relink' => $this->relink,
            'association' => $this->association,
            'notes' => $this->notes,
            'records' => array_map(static fn(LibraryCheckEntry $entry): array => $entry->toArray(), $this->entriesWithIssues()),
        ];
    }
}
