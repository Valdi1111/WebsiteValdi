<?php

namespace App\AnimeBundle\Entity;

use App\AnimeBundle\Repository\ListAnimeSequelsRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * The direct sequels of an anime of a cached list, as its tracker gives them (anime:sequels:check). They are not in
 * ListAnime, whose rows are deleted and inserted again at every refresh.
 */
#[ORM\Table(name: 'anime_list_sequels')]
#[ORM\Entity(repositoryClass: ListAnimeSequelsRepository::class)]
class ListAnimeSequels
{
    #[ORM\Id]
    #[ORM\Column]
    private int $id;

    #[ORM\Id]
    #[ORM\Column(length: 50)]
    private string $tracker;

    /** @var list<array{id: int, title: string, format: ?string, start_date: ?string, url: string}>|null see TrackerAnimeNode, null: never read */
    #[ORM\Column(nullable: true)]
    private ?array $sequels = null;

    /** The last time that the tracker was asked, also when it answered with an error */
    #[ORM\Column]
    private \DateTimeImmutable $checkedAt;

    public function __construct(string $tracker, int $id)
    {
        $this->tracker = $tracker;
        $this->id = $id;
    }

    /**
     * @param list<array{id: int, title: string, format: ?string, start_date: ?string, url: string}>|null $sequels null when
     *        they could not be read: the ones already known stay
     */
    public function update(?array $sequels, \DateTimeImmutable $checkedAt): static
    {
        $this->sequels = $sequels ?? $this->sequels;
        $this->checkedAt = $checkedAt;

        return $this;
    }
}
