<?php

namespace App\AnimeBundle\Entity;

use App\AnimeBundle\Repository\HiddenSequelRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * A sequel that an admin hid in the Dashboard: it stays hidden, whatever the tracker says later.
 */
#[ORM\Table(name: 'anime_hidden_sequel')]
#[ORM\Entity(repositoryClass: HiddenSequelRepository::class)]
class HiddenSequel
{
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 50)]
        private readonly string $tracker,
        /** The id of the sequel on the tracker */
        #[ORM\Id]
        #[ORM\Column]
        private readonly int $id,
    ) {
    }

    public function getTracker(): string
    {
        return $this->tracker;
    }

    public function getId(): int
    {
        return $this->id;
    }
}
