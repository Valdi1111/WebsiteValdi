<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Model\Channel;
use App\BooksBundle\Service\BooksTopicProvider;
use App\CoreBundle\Entity\User;
use PHPUnit\Framework\TestCase;

/**
 * The library topics in the site's Mercure cookie: two templates covering every list, only for the readers of the
 * libraries, and never dropped (the pages have no polling).
 */
class BooksTopicProviderTest extends TestCase
{
    public function testTheReadersGetEveryListOfTheLibraries(): void
    {
        $provider = new BooksTopicProvider();

        self::assertSame([Channel::LIBRARY_LIST_TEMPLATE, Channel::LIBRARY_SHELF_TEMPLATE], $provider->topicsFor(new User(), ['ROLE_USER', 'ROLE_USER_BOOKS']));
        self::assertSame([], $provider->topicsFor(new User(), ['ROLE_USER', 'ROLE_USER_ANIME']));
        self::assertFalse($provider->canBeDropped());
    }

    public function testTheTemplatesCoverTheTopicsThePagesListenTo(): void
    {
        // What a Mercure 0.x hub does with a simple expansion: one path segment
        $matches = static function (string $template, string $topic): bool {
            $pattern = '#^' . preg_replace('/\\\\\{\w+\\\\\}/', '[^/]+', preg_quote($template, '#')) . '$#';

            return (bool) preg_match($pattern, $topic);
        };
        $covered = static fn(string $topic): bool => $matches(Channel::LIBRARY_LIST_TEMPLATE, $topic) || $matches(Channel::LIBRARY_SHELF_TEMPLATE, $topic);

        foreach ([Channel::LIBRARY_ALL, Channel::LIBRARY_SHELVES, Channel::LIBRARY_NOT_IN_SHELVES, sprintf(Channel::LIBRARY_SHELVES_ID, 12)] as $topic) {
            self::assertTrue($covered($topic), $topic);
        }
        self::assertFalse($covered('https://books.valdi.ovh/other/all'));
    }
}
