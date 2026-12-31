<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Model\Channel;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Service\Mercure\MercureTopicProviderInterface;

/**
 * The Mercure topic of the books for the site's authorization cookie (see src/CoreBundle/src/Service/Mercure/README.md),
 * for the users with ROLE_USER_BOOKS, who may read every library through the API anyway. The one of the operations is
 * given by the ActivityTopicProvider of the CoreBundle.
 */
readonly class BooksTopicProvider implements MercureTopicProviderInterface
{
    public function topicsFor(User $user, array $roles): array
    {
        return in_array('ROLE_USER_BOOKS', $roles, true)
            ? [Channel::EVERY_LIBRARY]
            : [];
    }
}
