<?php

namespace App\MangaBundle\Service\Live;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Service\Mercure\MercureTopicProviderInterface;

/**
 * The Mercure topics of the manga for the site's authorization cookie (see src/CoreBundle/src/Service/Mercure/README.md):
 * the operations only for the admins, as in the API.
 */
readonly class MangaTopicProvider implements MercureTopicProviderInterface
{
    public function topicsFor(User $user, array $roles): array
    {
        return array_keys(array_filter([
            MangaTopics::CHANGES => in_array('ROLE_USER_MANGA', $roles, true),
            MangaTopics::OPERATIONS => in_array('ROLE_ADMIN_MANGA', $roles, true),
        ]));
    }
}
