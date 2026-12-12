<?php

namespace App\Tests\AnimeBundle\Service\Live;

use App\AnimeBundle\Service\Live\AnimeTopicProvider;
use App\AnimeBundle\Service\Live\AnimeTopics;
use App\CoreBundle\Entity\User;
use PHPUnit\Framework\TestCase;

/**
 * The live download topics in the site's Mercure cookie: the downloads for their readers, the failures for the admins.
 */
class AnimeTopicProviderTest extends TestCase
{
    public function testTopicsByRole(): void
    {
        $provider = new AnimeTopicProvider();

        self::assertSame([AnimeTopics::DOWNLOADS], $provider->topicsFor(new User(), ['ROLE_USER', 'ROLE_USER_ANIME']));
        self::assertSame([AnimeTopics::DOWNLOADS, AnimeTopics::DOWNLOAD_FAILURES], $provider->topicsFor(new User(), ['ROLE_USER_ANIME', 'ROLE_ADMIN_ANIME']));
        self::assertSame([], $provider->topicsFor(new User(), ['ROLE_USER', 'ROLE_USER_BOOKS']));
    }
}
