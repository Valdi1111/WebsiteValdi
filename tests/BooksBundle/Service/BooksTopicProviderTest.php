<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Model\Channel;
use App\BooksBundle\Service\BooksTopicProvider;
use App\CoreBundle\Entity\User;
use PHPUnit\Framework\TestCase;

/**
 * The library topics in the site's Mercure cookie: two templates covering every list, only for the readers of the
 * libraries.
 */
class BooksTopicProviderTest extends TestCase
{
    public function testTheReadersGetEveryListOfTheLibraries(): void
    {
        $provider = new BooksTopicProvider();

        self::assertSame([Channel::LIBRARY_LIST_TEMPLATE, Channel::LIBRARY_SHELF_TEMPLATE], $provider->topicsFor(new User(), ['ROLE_USER', 'ROLE_USER_BOOKS']));
        self::assertSame([], $provider->topicsFor(new User(), ['ROLE_USER', 'ROLE_USER_ANIME']));
    }

    public function testTheTemplatesCoverTheTopicsThePagesListenTo(): void
    {
        // What a Mercure 0.x hub does with a simple expansion: one path segment
        $matches = static function (string $template, string $topic): bool {
            $pattern = '#^' . preg_replace('/\\\\\{\w+\\\\\}/', '[^/]+', preg_quote($template, '#')) . '$#';

            return (bool) preg_match($pattern, $topic);
        };
        $covered = static fn(string $topic): bool => $matches(Channel::LIBRARY_LIST_TEMPLATE, $topic) || $matches(Channel::LIBRARY_SHELF_TEMPLATE, $topic);

        foreach ([1, 4] as $library) {
            foreach ([sprintf(Channel::LIBRARY_ALL, $library), sprintf(Channel::LIBRARY_NOT_IN_SHELVES, $library), sprintf(Channel::LIBRARY_SHELVES_ID, $library, 12)] as $topic) {
                self::assertTrue($covered($topic), $topic);
            }
        }
        self::assertFalse($covered('https://books.valdi.ovh/other/1/all'));
        self::assertFalse($covered('https://books.valdi.ovh/libraries/1/shelves/12/more'));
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
