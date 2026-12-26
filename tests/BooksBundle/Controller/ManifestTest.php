<?php

namespace App\Tests\BooksBundle\Controller;

use App\Tests\CoreBundle\Controller\WithoutDatabaseClientTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * The manifest of the installed app: the reader needs the whole screen, in both orientations.
 */
class ManifestTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    public function testTheInstalledAppHasNoBarOfTheBrowserAndFollowsTheDevice(): void
    {
        $this->roles = ['ROLE_USER_BOOKS' => self::role('ROLE_USER_BOOKS', 'Books', 'Books')];
        $client = $this->createClientWithoutDatabase();
        $this->logIn($client, $this->createUser(['ROLE_USER_BOOKS']));

        $client->request('GET', self::url('books.domain_name', '/manifest'));

        self::assertResponseIsSuccessful();
        $manifest = self::jsonResponse($client);
        self::assertSame('standalone', $manifest['display']);
        // It would come before "display"
        self::assertArrayNotHasKey('display_override', $manifest);
        // It would lock the app
        self::assertArrayNotHasKey('orientation', $manifest);
    }
}
