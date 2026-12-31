<?php

namespace App\CoreBundle\Entity;

use App\CoreBundle\Repository\OpenedFileRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A file a user opened in a file manager (OpenedFilesTrait), with where its playback was left when it is a video or an
 * audio. The last ones are the recent files of the file manager.
 *
 * A file is known by its path only: moved or renamed outside the file manager, it is another file here.
 *
 * Written and read by OpenedFileRepository, without the entity manager: this class is its table.
 */
#[ORM\UniqueConstraint(name: 'IDX_opened_file_path', columns: ['file_manager', 'path', 'user_id'])]
#[ORM\Index(name: 'IDX_opened_file_recent', columns: ['user_id', 'file_manager', 'updated_at'])]
#[ORM\Table(name: 'filemanager_opened_file')]
#[ORM\Entity(repositoryClass: OpenedFileRepository::class)]
class OpenedFile
{
    /** The longest path the unique index has room for (3072 bytes); a longer one is not remembered */
    public const int PATH_MAX_LENGTH = 700;

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private User $user;

    /** Which root the path is in: FileManagerTrait::getFileManagerKey() */
    #[ORM\Column(length: 32)]
    private string $fileManager;

    /** As FileManagerRoot gives it ("/a/b.mkv"); the collation tells apart the names the disk tells apart */
    #[ORM\Column(length: self::PATH_MAX_LENGTH, options: ['collation' => 'utf8mb4_bin'])]
    private string $path;

    /** Seconds; null for a file that was only opened */
    #[ORM\Column(nullable: true)]
    private ?int $position = null;

    /** Seconds, set with the position */
    #[ORM\Column(nullable: true)]
    private ?int $duration = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $updatedAt;
}
