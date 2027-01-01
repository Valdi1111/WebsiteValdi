<?php

namespace App\HoyoverseBundle\Entity;

use App\GamesBundle\Model\Code\RedeemedCodeInterface;
use App\GamesBundle\Model\Code\RedeemedCodeTrait;
use App\HoyoverseBundle\Repository\HoyoverseRedeemedCodeRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Table(name: 'hoyoverse_redeemed_code')]
#[ORM\UniqueConstraint(name: 'UNIQ_hoyoverse_redeemed_code', columns: ['hoyoverse_game_profile_id', 'code'])]
#[ORM\Entity(repositoryClass: HoyoverseRedeemedCodeRepository::class)]
class HoyoverseRedeemedCode implements RedeemedCodeInterface
{
    use RedeemedCodeTrait;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'hoyoverse_game_profile_id', nullable: false, onDelete: 'CASCADE')]
    private HoyoverseGameProfile $gameProfile;

    public function __construct(HoyoverseGameProfile $gameProfile, string $code)
    {
        $this->gameProfile = $gameProfile;
        $this->code = $code;
    }

    public function getGameProfile(): HoyoverseGameProfile
    {
        return $this->gameProfile;
    }
}
