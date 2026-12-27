<?php

namespace App\HoyoverseBundle\Model\Game;

use App\GamesBundle\Model\Game\RuntimeAccountDataInterface;
use App\HoyoverseBundle\Service\Pull\HoyoverseServerTimezoneResolver;
use Symfony\Contracts\Service\Attribute\Required;

/**
 * Timezone of the game servers, for the game services that turn server time into instants.
 */
trait ServerTimezoneTrait
{
    private ?HoyoverseServerTimezoneResolver $serverTimezoneResolver = null;

    public function getServerTimezoneResolver(): ?HoyoverseServerTimezoneResolver
    {
        return $this->serverTimezoneResolver;
    }

    #[Required]
    public function setServerTimezoneResolver(HoyoverseServerTimezoneResolver $serverTimezoneResolver): void
    {
        $this->serverTimezoneResolver = $serverTimezoneResolver;
    }

    private function getServerTimezone(RuntimeAccountDataInterface $account): \DateTimeZone
    {
        return ($this->serverTimezoneResolver ?? throw new \LogicException('The server timezone resolver is not set.'))
            ->getServerTimezoneForRegion((string) $account->getGameProfile()->getRegion());
    }
}
