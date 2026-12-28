<?php

namespace App\MangaBundle\Entity;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Repository\ProgressRepository;
use Doctrine\DBAL\Schema\DefaultExpression\CurrentTimestamp;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Where a user is in a part. No row: never opened, or marked as unread.
 */
#[ORM\Index(name: 'FK_manga_progress_part', columns: ['part_id'])]
#[ORM\Index(name: 'FK_manga_progress_user', columns: ['user_id'])]
#[ORM\Table(name: 'manga_progress')]
#[ORM\Entity(repositoryClass: ProgressRepository::class)]
class Progress
{
    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Part::class)]
    #[ORM\JoinColumn(name: 'part_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private Part $part;

    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private User $user;

    /** From 1 */
    #[ORM\Column(options: ['default' => 1])]
    private int $page = 1;

    /** How much of the page is above the screen, from 0 to 1: a page of a manhwa can be many screens high */
    #[ORM\Column(options: ['default' => 0])]
    private float $pageOffset = 0;

    /** The user reached the last page once: opening the part again does not undo it */
    #[ORM\Column(options: ['default' => false])]
    private bool $finished = false;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, options: ['default' => new CurrentTimestamp()])]
    private \DateTimeImmutable $lastRead;

    public function __construct(Part $part, User $user)
    {
        $this->part = $part;
        $this->user = $user;
        $this->lastRead = new \DateTimeImmutable();
    }

    public function getPart(): Part
    {
        return $this->part;
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function getPage(): int
    {
        return $this->page;
    }

    public function getPageOffset(): float
    {
        return $this->pageOffset;
    }

    public function isFinished(): bool
    {
        return $this->finished;
    }

    public function getLastRead(): \DateTimeImmutable
    {
        return $this->lastRead;
    }

    /**
     * The same place as in another part, which this one replaces.
     */
    public function copyFrom(self $other): static
    {
        $this->page = $other->page;
        $this->pageOffset = $other->pageOffset;
        $this->finished = $other->finished;
        $this->lastRead = $other->lastRead;

        return $this;
    }

    /**
     * A place after the last page becomes the last page.
     */
    public function limitTo(int $pages): static
    {
        if ($pages > 0 && $this->page > $pages) {
            $this->page = $pages;
            $this->pageOffset = 0;
        }

        return $this;
    }

    /**
     * The user is at a page now.
     */
    public function read(int $page, bool $finished = false, float $pageOffset = 0): static
    {
        $this->page = $page;
        $this->pageOffset = $pageOffset;
        $this->finished = $this->finished || $finished;
        $this->lastRead = new \DateTimeImmutable();

        return $this;
    }
}
