<?php

namespace App\ElementagamesBundle\Model\Sdk;

use App\ElementagamesBundle\Entity\ElementagamesAccount;

/**
 * Credentials of a signed-in passport session: the token pair and the device id it is bound to.
 */
final readonly class ElementaSession
{
    public function __construct(
        #[\SensitiveParameter]
        public string $channelToken,
        #[\SensitiveParameter]
        public string $heiToken,
        public string $udid,
    ) {
    }

    public static function ofAccount(ElementagamesAccount $account): self
    {
        return new self((string) $account->getChannelToken(), (string) $account->getHeiToken(), (string) $account->getUdid());
    }
}
