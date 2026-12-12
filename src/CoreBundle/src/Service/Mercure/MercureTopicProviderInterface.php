<?php

namespace App\CoreBundle\Service\Mercure;

use App\CoreBundle\Entity\User;
use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * The Mercure topics a bundle lets a user receive, for the one authorization cookie of the site (MercureCookie, see
 * src/CoreBundle/src/Service/Mercure/README.md). Every implementation is collected automatically.
 *
 * A provider gives only what the user may already read through the API of its bundle: its own role check, and for
 * per-user data (game profiles) only the user's own.
 */
#[AutoconfigureTag(self::TAG)]
interface MercureTopicProviderInterface
{
    public const string TAG = 'core.mercure_topic_provider';

    /**
     * Topic selectors (exact topics or URI templates, see the README for the hub versions they need) for $user.
     *
     * @param list<string> $roles the user's roles, inherited ones included
     * @return list<string>
     */
    public function topicsFor(User $user, array $roles): array;

    /**
     * Whether these topics can be left out of a cookie that grew too big: true only when the pages that subscribe to
     * them notice it (they are told which topics were granted) and fall back to polling.
     */
    public function canBeDropped(): bool;
}
