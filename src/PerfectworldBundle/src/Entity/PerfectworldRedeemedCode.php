<?php

namespace App\PerfectworldBundle\Entity;

use App\GamesBundle\Model\Code\RedeemedCodeInterface;
use App\GamesBundle\Model\Code\RedeemedCodeTrait;
use App\PerfectworldBundle\Repository\PerfectworldRedeemedCodeRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Table(name: 'perfectworld_redeemed_code')]
#[ORM\UniqueConstraint(name: 'UNIQ_perfectworld_redeemed_code', columns: ['perfectworld_game_profile_id', 'code'])]
#[ORM\Entity(repositoryClass: PerfectworldRedeemedCodeRepository::class)]
class PerfectworldRedeemedCode implements RedeemedCodeInterface
{
    use RedeemedCodeTrait;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'perfectworld_game_profile_id', nullable: false, onDelete: 'CASCADE')]
    private PerfectworldGameProfile $gameProfile;

    public function __construct(PerfectworldGameProfile $gameProfile, string $code)
    {
        $this->gameProfile = $gameProfile;
        $this->code = $code;
    }

    public function getGameProfile(): PerfectworldGameProfile
    {
        return $this->gameProfile;
    }
}
