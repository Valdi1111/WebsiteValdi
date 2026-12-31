<?php

namespace App\BooksBundle\Entity;

use App\BooksBundle\Repository\BookProgressRepository;
use App\CoreBundle\Entity\User;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\Ignore;

#[ORM\Index(name: 'FK_book_progress_book', columns: ['book_id'])]
#[ORM\Index(name: 'FK_book_progress_user', columns: ['user_id'])]
#[ORM\Table(name: 'book_progress')]
#[ORM\Entity(repositoryClass: BookProgressRepository::class)]
class BookProgress
{
    use TextAnchorTrait;

    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: Book::class, inversedBy: 'bookProgresses')]
    #[ORM\JoinColumn(name: 'book_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private ?Book $book = null;

    #[ORM\Id]
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    private ?User $user = null;

    #[ORM\Column(length: 255, nullable: true)]
    private ?string $position = null;

    /** Up to 64 characters of the book's text from the saved position (the exact text of its anchor) */
    #[ORM\Column(length: 255, nullable: true)]
    private ?string $text = null;

    #[ORM\Column(options: ["default" => "0"])]
    private int $current = 0;

    #[ORM\Column(options: ["default" => "0"])]
    private int $total = 0;

    #[ORM\Column(options: ["default" => "0"])]
    private float $fraction = 0.0;

    /** null: never read here (marked as read without being opened, or only added) */
    #[ORM\Column(type: Types::DATETIME_MUTABLE, nullable: true)]
    private ?\DateTimeInterface $lastRead = null;

    #[Ignore]
    public function getBook(): ?Book
    {
        return $this->book;
    }

    public function setBook(?Book $book): self
    {
        $this->book = $book;

        return $this;
    }

    public function getBookId(): ?int
    {
        return $this->getBook()?->getId();
    }

    #[Ignore]
    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): self
    {
        $this->user = $user;

        return $this;
    }

    public function getUserId(): ?int
    {
        return $this->getUser()?->getId();
    }

    #[Groups(['book:list'])]
    public function getPosition(): ?string
    {
        return $this->position;
    }

    public function setPosition(?string $position): static
    {
        $this->position = $position;

        return $this;
    }

    public function getText(): ?string
    {
        return $this->text;
    }

    public function setText(?string $text): static
    {
        $this->text = $text;

        return $this;
    }

    /**
     * Sets the anchor of the position all at once (see TextAnchorTrait); no argument clears it.
     */
    public function setAnchor(?string $text = null, ?string $prefix = null, ?string $sectionHref = null): static
    {
        return $this->setText($text)->setPrefix($prefix)->setSuffix(null)->setSectionHref($sectionHref);
    }

    #[Groups(['book:list'])]
    public function getCurrent(): int
    {
        return $this->current;
    }

    public function setCurrent(int $current): static
    {
        $this->current = $current;

        return $this;
    }

    #[Groups(['book:list'])]
    public function getTotal(): int
    {
        return $this->total;
    }

    public function setTotal(int $total): static
    {
        $this->total = $total;

        return $this;
    }

    #[Groups(['book:list'])]
    public function getFraction(): float
    {
        return $this->fraction;
    }

    public function setFraction(float $fraction): static
    {
        $this->fraction = $fraction;

        return $this;
    }

    #[Groups(['book:list'])]
    public function getLastRead(): ?\DateTimeInterface
    {
        return $this->lastRead;
    }

    public function setLastRead(?\DateTimeInterface $lastRead): static
    {
        $this->lastRead = $lastRead;

        return $this;
    }

    /**
     * The place of the same user in another book (Relinker).
     */
    public function copyFrom(self $other): static
    {
        return $this->setPosition($other->position)
            ->setAnchor($other->text, $other->prefix, $other->sectionHref)
            ->setCurrent($other->current)
            ->setTotal($other->total)
            ->setFraction($other->fraction)
            ->setLastRead($other->lastRead);
    }

    public function updateLastRead(): static
    {
        $this->lastRead = new \DateTime();

        return $this;
    }

}
