<?php

namespace App\AnimeBundle\Service\Live;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Service\Mercure\MercureTopicProviderInterface;

/**
 * The live download topics in the site's Mercure cookie (see src/CoreBundle/src/Service/Mercure/README.md): the
 * downloads for the users who can read them, the failures for the admins.
 */
readonly class AnimeTopicProvider implements MercureTopicProviderInterface
{
    public function topicsFor(User $user, array $roles): array
    {
        $topics = [];
        if (in_array('ROLE_USER_ANIME', $roles, true)) {
            $topics[] = AnimeTopics::DOWNLOADS;
        }
        if (in_array('ROLE_ADMIN_ANIME', $roles, true)) {
            $topics[] = AnimeTopics::DOWNLOAD_FAILURES;
        }

        return $topics;
    }
}
