<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Model\Channel;
use App\BooksBundle\Service\BooksTopicProvider;
use App\CoreBundle\Entity\User;
use PHPUnit\Framework\TestCase;

/**
 * The library topics in the site's Mercure cookie: the one every update carries (BookUpdatePublisherTest), only for
 * the readers of the libraries.
 */
class BooksTopicProviderTest extends TestCase
{
    public function testTheReadersGetEveryListOfTheLibraries(): void
    {
        $provider = new BooksTopicProvider();

        self::assertSame([Channel::EVERY_LIBRARY], $provider->topicsFor(new User(), ['ROLE_USER', 'ROLE_USER_BOOKS']));
        self::assertSame([], $provider->topicsFor(new User(), ['ROLE_USER', 'ROLE_USER_ANIME']));
    }

    public function testThePagesListenToTheSameTopics(): void
    {
        // useMercureTopic.js repeats the topics of Channel
        $script = (string) file_get_contents(dirname(__DIR__, 3) . '/src/BooksBundle/assets/components/library/list/useMercureTopic.js');

        foreach ([
            sprintf(str_replace('%d', '%s', Channel::LIBRARY_ALL), '${libraryId}'),
            sprintf(str_replace('%d', '%s', Channel::LIBRARY_NOT_IN_SHELVES), '${libraryId}'),
            sprintf(str_replace('%d', '%s', Channel::LIBRARY_SHELVES_ID), '${libraryId}', '${shelfId}'),
        ] as $topic) {
            self::assertStringContainsString("`$topic`", $script);
        }
    }
}
