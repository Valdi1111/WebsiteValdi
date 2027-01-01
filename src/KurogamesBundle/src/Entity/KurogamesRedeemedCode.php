<?php

namespace App\KurogamesBundle\Entity;

use App\GamesBundle\Model\Code\RedeemedCodeInterface;
use App\GamesBundle\Model\Code\RedeemedCodeTrait;
use App\KurogamesBundle\Repository\KurogamesRedeemedCodeRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Table(name: 'kurogames_redeemed_code')]
#[ORM\UniqueConstraint(name: 'UNIQ_kurogames_redeemed_code', columns: ['kurogames_game_profile_id', 'code'])]
#[ORM\Entity(repositoryClass: KurogamesRedeemedCodeRepository::class)]
class KurogamesRedeemedCode implements RedeemedCodeInterface
{
    use RedeemedCodeTrait;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'kurogames_game_profile_id', nullable: false, onDelete: 'CASCADE')]
    private KurogamesGameProfile $gameProfile;

    public function __construct(KurogamesGameProfile $gameProfile, string $code)
    {
        $this->gameProfile = $gameProfile;
        $this->code = $code;
    }

    public function getGameProfile(): KurogamesGameProfile
    {
        return $this->gameProfile;
    }
}
