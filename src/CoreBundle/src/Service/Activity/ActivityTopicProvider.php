<?php

namespace App\CoreBundle\Service\Activity;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Model\Activity\ActivitySite;
use App\CoreBundle\Service\Mercure\MercureTopicProviderInterface;

/**
 * The topic of the operations of each site, for its admins, as in the API.
 */
readonly class ActivityTopicProvider implements MercureTopicProviderInterface
{
    public function topicsFor(User $user, array $roles): array
    {
        $sites = array_filter(ActivitySite::cases(), static fn (ActivitySite $site): bool => in_array($site->adminRole(), $roles, true));

        return array_map(static fn (ActivitySite $site): string => $site->topic(), array_values($sites));
    }
}
