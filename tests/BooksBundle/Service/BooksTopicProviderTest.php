<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Model\Channel;
use App\BooksBundle\Service\BooksTopicProvider;
use App\CoreBundle\Entity\User;
use PHPUnit\Framework\TestCase;

/**
 * The topic of the books in the site's Mercure cookie, only for the readers of the libraries, and that the pages listen to
 * the same one.
 */
class BooksTopicProviderTest extends TestCase
{
    public function testTheReadersGetEveryListOfTheLibraries(): void
    {
        $provider = new BooksTopicProvider();

        self::assertSame([Channel::EVERY_LIBRARY], $provider->topicsFor(new User(), ['ROLE_USER', 'ROLE_USER_BOOKS']));
        self::assertSame([], $provider->topicsFor(new User(), ['ROLE_USER', 'ROLE_USER_ANIME']));
    }

    public function testThePagesListenToTheSameTopic(): void
    {
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/src/BooksBundle/assets/components/live/useBookUpdates.js');

        self::assertStringContainsString('"' . Channel::EVERY_LIBRARY . '"', $script);
    }
}
