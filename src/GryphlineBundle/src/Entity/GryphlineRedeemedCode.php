<?php

namespace App\GryphlineBundle\Entity;

use App\GamesBundle\Model\Code\RedeemedCodeInterface;
use App\GamesBundle\Model\Code\RedeemedCodeTrait;
use App\GryphlineBundle\Repository\GryphlineRedeemedCodeRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Table(name: 'gryphline_redeemed_code')]
#[ORM\UniqueConstraint(name: 'UNIQ_gryphline_redeemed_code', columns: ['gryphline_game_profile_id', 'code'])]
#[ORM\Entity(repositoryClass: GryphlineRedeemedCodeRepository::class)]
class GryphlineRedeemedCode implements RedeemedCodeInterface
{
    use RedeemedCodeTrait;

    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'gryphline_game_profile_id', nullable: false, onDelete: 'CASCADE')]
    private GryphlineGameProfile $gameProfile;

    public function __construct(GryphlineGameProfile $gameProfile, string $code)
    {
        $this->gameProfile = $gameProfile;
        $this->code = $code;
    }

    public function getGameProfile(): GryphlineGameProfile
    {
        return $this->gameProfile;
    }
}
