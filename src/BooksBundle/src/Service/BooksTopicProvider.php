<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Model\Channel;
use App\CoreBundle\Entity\User;
use App\CoreBundle\Service\Mercure\MercureTopicProviderInterface;

/**
 * The Mercure topics of the library lists for the site's authorization cookie (see
 * src/CoreBundle/src/Service/Mercure/README.md): every list of every library, through the topic they share, for the
 * users with ROLE_USER_BOOKS, who may read every library through the API anyway.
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
