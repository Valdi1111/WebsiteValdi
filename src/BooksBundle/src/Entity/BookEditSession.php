<?php

namespace App\BooksBundle\Entity;

use App\BooksBundle\Repository\BookEditSessionRepository;
use App\CoreBundle\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * An open EPUB editor session on a book: its file was extracted into a working copy (EpubWorkingCopy), where the
 * editor writes, and "Save" rebuilds the .epub from it (BookEditor).
 *
 * - The fingerprint of the .epub (size, mtime, sha1) tells whether the file changed on disk since it was extracted
 *   or last saved (e.g. replaced through the file manager).
 * - The entries are the zip entries of the file as extracted or last saved, in their zip order, with the sha1 of
 *   their content: every path asked by the browser is looked up in this list, and a file of the working copy whose
 *   sha1 differs is "modified". The list only changes when the session opens and on a Save, both under the lock of
 *   the book.
 * - dirty becomes true on every write into the working copy and false after a Save: the library shows "unsaved
 *   changes" from it.
 *
 * One session per book (the book is the primary key); it goes away with the book. Unidirectional on purpose: an
 * inverse one-to-one on Book would be loaded with every book of the lists.
 */
#[ORM\Table(name: 'book_edit_session')]
#[ORM\Entity(repositoryClass: BookEditSessionRepository::class)]
class BookEditSession
{
    #[ORM\Id]
    #[ORM\OneToOne(targetEntity: Book::class)]
    #[ORM\JoinColumn(name: 'book_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private Book $book;

    /** Who opened the session */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $user = null;

    #[ORM\Column(type: Types::BIGINT)]
    private string $sourceSize = '0';

    /** Last modification of the .epub (Unix time) */
    #[ORM\Column(type: Types::BIGINT)]
    private string $sourceMtime = '0';

    #[ORM\Column(length: 40)]
    private string $sourceSha1 = '';

    /**
     * @var list<array{name: string, sha1: string, size: int}>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $entries = [];

    #[ORM\Column(options: ['default' => 0])]
    private bool $dirty = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $created;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updated;

    /** The last Save; null until the first one of the session (which writes the .bak) */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $lastSaved = null;

    public function __construct(Book $book, ?User $user)
    {
        $this->book = $book;
        $this->user = $user;
        $this->created = new \DateTimeImmutable();
        $this->updated = $this->created;
    }

    public function getBook(): Book
    {
        return $this->book;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    /**
     * @return array{size: int, mtime: int, sha1: string}
     */
    public function getSourceFingerprint(): array
    {
        return ['size' => (int) $this->sourceSize, 'mtime' => (int) $this->sourceMtime, 'sha1' => $this->sourceSha1];
    }

    /**
     * @param array{size: int, mtime: int, sha1: string} $fingerprint
     */
    public function setSourceFingerprint(array $fingerprint): static
    {
        $this->sourceSize = (string) $fingerprint['size'];
        $this->sourceMtime = (string) $fingerprint['mtime'];
        $this->sourceSha1 = $fingerprint['sha1'];

        return $this;
    }

    /**
     * @return list<array{name: string, sha1: string, size: int}>
     */
    public function getEntries(): array
    {
        return $this->entries;
    }

    /**
     * @param list<array{name: string, sha1: string, size: int}> $entries
     */
    public function setEntries(array $entries): static
    {
        $this->entries = $entries;

        return $this;
    }

    public function isDirty(): bool
    {
        return $this->dirty;
    }

    public function setDirty(bool $dirty): static
    {
        $this->dirty = $dirty;
        $this->updated = new \DateTimeImmutable();

        return $this;
    }

    public function getCreated(): \DateTimeImmutable
    {
        return $this->created;
    }

    public function getUpdated(): \DateTimeImmutable
    {
        return $this->updated;
    }

    public function getLastSaved(): ?\DateTimeImmutable
    {
        return $this->lastSaved;
    }

    public function setLastSaved(?\DateTimeImmutable $lastSaved): static
    {
        $this->lastSaved = $lastSaved;
        $this->updated = $lastSaved ?? new \DateTimeImmutable();

        return $this;
    }
}
