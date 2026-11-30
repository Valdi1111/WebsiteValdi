<?php

namespace App\KurogamesBundle\Model;

use App\CoreBundle\Entity\User;
use App\GamesBundle\Model\Game\RuntimeAccountDataInterface;
use App\KurogamesBundle\Entity\KurogamesAccount;
use App\KurogamesBundle\Entity\KurogamesGameProfile;

/**
 * Game profile a game service reads the launcher API for. It holds no credentials: the oauth code of each read
 * comes from KurogamesSessionService, which renews the tokens of the account when needed.
 */
class RuntimeAccountData implements RuntimeAccountDataInterface
{
    private KurogamesGameProfile $gameProfile;

    public function getGameProfile(): KurogamesGameProfile
    {
        return $this->gameProfile;
    }

    public function setGameProfile(KurogamesGameProfile $gameProfile): self
    {
        $this->gameProfile = $gameProfile;

        return $this;
    }

    public function getAccount(): KurogamesAccount
    {
        return $this->getGameProfile()->getAccount();
    }

    public function getUser(): ?User
    {
        return $this->getAccount()->getUser();
    }
}
