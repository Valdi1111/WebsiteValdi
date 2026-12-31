<?php

namespace App\AnimeBundle\Entity;

use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Model\Reorganization\ReorganizationKind;
use App\AnimeBundle\Model\Reorganization\SeasonFolderOperationState;
use App\AnimeBundle\Repository\SeasonFolderOperationRepository;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Journal of a season folder operation (see the bundle README, "Journal and recovery").
 *
 * Written before the first file moves. An operation left "prepared" or "db_saved" (the process died, a file could
 * not be moved back) blocks the library until the recovery runs.
 */
#[ORM\Index(name: 'IDX_state', columns: ['state'])]
#[ORM\Table(name: 'anime_season_folder_operation')]
#[ORM\Entity(repositoryClass: SeasonFolderOperationRepository::class)]
class SeasonFolderOperation
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 20, enumType: ReorganizationKind::class)]
    private ReorganizationKind $kind;

    #[ORM\Column(length: 50)]
    private string $tracker;

    #[ORM\Column(options: ['unsigned' => true])]
    private int $trackerId;

    #[ORM\Column(length: 20, enumType: SeasonFolderOperationState::class)]
    private SeasonFolderOperationState $state = SeasonFolderOperationState::prepared;

    /**
     * The library of the target folder: the temporary names, the targets, the folders created and the .plexmatch are
     * in it. The source of each move has its own (source_library). "series" for operations older than this column.
     */
    #[ORM\Column(name: 'library_type', length: 20, enumType: Library::class, options: ['default' => Library::series])]
    private Library $library = Library::series;

    /** Random part of the temporary names (".reorg-<token>-<n>") */
    #[ORM\Column(length: 32)]
    private string $token;

    /**
     * One entry per file: download_id (null for a file without record), the library of the source (source_library:
     * missing in operations older than the films library, read as "series" by sourceLibraryOf()), source/temp/target
     * folder and name, dev, ino, size. The temporary and target names are in the operation's library.
     *
     * @var list<array{download_id: ?int, source_library?: string, source_folder: string, source_name: string, temp_folder: string, temp_name: string, target_folder: string, target_name: string, dev: int, ino: int, size: int}>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $moves = [];

    /**
     * Folders the operation creates, top-down (the series folder before the season folder), each with the inode it
     * got: written before they are created (inode null), the inode saved right after each mkdir(). An undo removes a
     * folder only when it still has that inode, so a folder the operation did not create (a failed or never reached
     * mkdir(), a folder made by hand meanwhile) is never removed. Null for operations older than this column.
     *
     * @var list<array{folder: string, ino: ?int}>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $createdFolders = null;

    /**
     * The ".plexmatch" the operation creates in a series folder it creates too: its folder and content. Removed again
     * if the operation is undone (only when the content is still the one written), so the folder can go.
     *
     * @var array{folder: string, content: string}|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $createdPlexmatch = null;

    /** Association before the operation (null when it did not exist). Not named "before": a reserved word in MySQL */
    #[ORM\Column(name: 'association_before', type: Types::JSON, nullable: true)]
    private ?array $before = null;

    /** Association after the operation (null when deleted) */
    #[ORM\Column(name: 'association_after', type: Types::JSON, nullable: true)]
    private ?array $after = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $error = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, insertable: false, updatable: false, options: ['default' => new CurrentTimestamp()])]
    private ?\DateTimeInterface $created = null;

    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $finished = null;

    public function __construct(ReorganizationKind $kind, string $tracker, int $trackerId, string $token)
    {
        $this->kind = $kind;
        $this->tracker = $tracker;
        $this->trackerId = $trackerId;
        $this->token = $token;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getKind(): ReorganizationKind
    {
        return $this->kind;
    }

    public function getTracker(): string
    {
        return $this->tracker;
    }

    public function getTrackerId(): int
    {
        return $this->trackerId;
    }

    public function getState(): SeasonFolderOperationState
    {
        return $this->state;
    }

    public function setState(SeasonFolderOperationState $state): static
    {
        $this->state = $state;

        return $this;
    }

    public function getToken(): string
    {
        return $this->token;
    }

    public function getLibrary(): Library
    {
        return $this->library;
    }

    public function setLibrary(Library $library): static
    {
        $this->library = $library;

        return $this;
    }

    /**
     * The library of the source of a move: "series" for a move written before the films library existed.
     *
     * @param array{source_library?: string} $move
     */
    public static function sourceLibraryOf(array $move): Library
    {
        return Library::tryFrom($move['source_library'] ?? '') ?? Library::series;
    }

    /**
     * @return list<array{download_id: ?int, source_library?: string, source_folder: string, source_name: string, temp_folder: string, temp_name: string, target_folder: string, target_name: string, dev: int, ino: int, size: int}>
     */
    public function getMoves(): array
    {
        return $this->moves;
    }

    public function setMoves(array $moves): static
    {
        $this->moves = $moves;

        return $this;
    }

    /**
     * The folders the operation creates, top-down
     *
     * @return list<string>
     */
    public function getCreatedFolders(): array
    {
        return array_map(static fn(array $entry): string => $entry['folder'], $this->createdFolders ?? []);
    }

    /**
     * @param list<string> $createdFolders top-down, none created yet
     */
    public function setCreatedFolders(array $createdFolders): static
    {
        $this->createdFolders = $createdFolders === []
            ? null
            : array_map(static fn(string $folder): array => ['folder' => $folder, 'ino' => null], array_values($createdFolders));

        return $this;
    }

    /**
     * Record that the operation created $folder, with its inode
     */
    public function markFolderCreated(string $folder, int $ino): static
    {
        $entries = $this->createdFolders ?? [];
        foreach ($entries as $i => $entry) {
            if ($entry['folder'] === $folder) {
                $entries[$i]['ino'] = $ino;
            }
        }
        // A new array: Doctrine compares JSON values to detect the change
        $this->createdFolders = array_values($entries);

        return $this;
    }

    /**
     * The inode $folder got when the operation created it, or null when it was not (or not yet known to be) created
     */
    public function getCreatedFolderInode(string $folder): ?int
    {
        foreach ($this->createdFolders ?? [] as $entry) {
            if ($entry['folder'] === $folder) {
                return $entry['ino'];
            }
        }

        return null;
    }

    /**
     * @return array{folder: string, content: string}|null
     */
    public function getCreatedPlexmatch(): ?array
    {
        return $this->createdPlexmatch;
    }

    /**
     * @param array{folder: string, content: string}|null $createdPlexmatch
     */
    public function setCreatedPlexmatch(?array $createdPlexmatch): static
    {
        $this->createdPlexmatch = $createdPlexmatch;

        return $this;
    }

    public function getBefore(): ?array
    {
        return $this->before;
    }

    public function setBefore(?array $before): static
    {
        $this->before = $before;

        return $this;
    }

    public function getAfter(): ?array
    {
        return $this->after;
    }

    public function setAfter(?array $after): static
    {
        $this->after = $after;

        return $this;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function setError(?string $error): static
    {
        $this->error = $error;

        return $this;
    }

    public function getCreated(): ?\DateTimeInterface
    {
        return $this->created;
    }

    public function getFinished(): ?\DateTimeInterface
    {
        return $this->finished;
    }

    public function setFinished(?\DateTimeInterface $finished): static
    {
        $this->finished = $finished;

        return $this;
    }
}
