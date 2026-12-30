<?php

namespace App\Tests\MangaBundle\Service\Live;

use App\CoreBundle\Entity\User;
use App\MangaBundle\Service\Live\MangaTopicProvider;
use App\MangaBundle\Service\Live\MangaTopics;
use PHPUnit\Framework\TestCase;

/**
 * The topic of the manga in the site's Mercure cookie, and that the pages listen to the same one.
 */
class MangaTopicProviderTest extends TestCase
{
    public function testTheChangesAreForTheReaders(): void
    {
        $provider = new MangaTopicProvider();

        // The roles are given with the inherited ones
        $this->assertSame([MangaTopics::CHANGES], $provider->topicsFor(new User(), ['ROLE_ADMIN_MANGA', 'ROLE_USER_MANGA', 'ROLE_USER']));
        $this->assertSame([], $provider->topicsFor(new User(), ['ROLE_USER_BOOKS', 'ROLE_USER']));
    }

    public function testThePagesListenToTheSameTopic(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 4) . '/src/MangaBundle/assets/components/live/liveTopics.js');

        $this->assertStringContainsString('"' . MangaTopics::CHANGES . '"', $script);
    }
}
