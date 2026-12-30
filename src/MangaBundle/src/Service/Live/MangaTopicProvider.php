<?php

namespace App\MangaBundle\Service\Live;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Service\Mercure\MercureTopicProviderInterface;

/**
 * The Mercure topic of the manga for the site's authorization cookie (see src/CoreBundle/src/Service/Mercure/README.md).
 * The one of the operations is given by the ActivityTopicProvider of the CoreBundle.
 */
readonly class MangaTopicProvider implements MercureTopicProviderInterface
{
    public function topicsFor(User $user, array $roles): array
    {
        return in_array('ROLE_USER_MANGA', $roles, true) ? [MangaTopics::CHANGES] : [];
    }
}
