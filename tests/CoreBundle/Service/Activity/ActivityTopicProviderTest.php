<?php

namespace App\Tests\CoreBundle\Service\Activity;

use App\CoreBundle\Entity\User;
use App\CoreBundle\Service\Activity\ActivityTopicProvider;
use PHPUnit\Framework\TestCase;

/**
 * The topics of the operations in the site's Mercure cookie, and that the pages listen to the same ones.
 */
class ActivityTopicProviderTest extends TestCase
{
    public function testEachSiteIsForItsAdmins(): void
    {
        $provider = new ActivityTopicProvider();

        // The roles are given with the inherited ones
        $this->assertSame(['https://manga.valdi.ovh/operations'], $provider->topicsFor(new User(), ['ROLE_ADMIN_MANGA', 'ROLE_USER_MANGA', 'ROLE_USER_BOOKS', 'ROLE_USER']));
        $this->assertSame(
            ['https://anime.valdi.ovh/operations', 'https://books.valdi.ovh/operations'],
            $provider->topicsFor(new User(), ['ROLE_ADMIN_BOOKS', 'ROLE_ADMIN_ANIME']),
        );
        $this->assertSame(['https://videos.valdi.ovh/operations'], $provider->topicsFor(new User(), ['ROLE_ADMIN_VIDEOS']));
        $this->assertSame([], $provider->topicsFor(new User(), ['ROLE_ADMIN', 'ROLE_USER_MANGA', 'ROLE_USER_VIDEOS', 'ROLE_USER']));
    }

    public function testThePagesListenToTheSameTopics(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 4) . '/src/CoreBundle/assets/components/activity/activities.js');

        $this->assertStringContainsString('`https://${site}.valdi.ovh/operations`', $script);
    }
}
