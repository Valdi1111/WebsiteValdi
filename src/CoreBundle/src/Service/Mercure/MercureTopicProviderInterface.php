<?php

namespace App\CoreBundle\Service\Mercure;

use App\CoreBundle\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The Mercure topics a bundle lets a user receive, for the one authorization cookie of the site (MercureCookie, see
 * src/CoreBundle/src/Service/Mercure/README.md). Every implementation is collected automatically.
 *
 * A provider gives only what the user may already read through the API of its bundle: its own role check, and for
 * per-user data (game profiles) only the user's own. Topics are a few per bundle, never one per item (one that every
 * update carries, or one per user): the cookie must keep the same small size whatever the user owns.
 */
#[AutoconfigureTag(self::TAG)]
interface MercureTopicProviderInterface
{
    public const string TAG = 'core.mercure_topic_provider';

    /**
     * The exact topics of $user.
     *
     * @param list<string> $roles the user's roles, inherited ones included
     * @return list<string>
     */
    public function topicsFor(User $user, array $roles): array;
}
