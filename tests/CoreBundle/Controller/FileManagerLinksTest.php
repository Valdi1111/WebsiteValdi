<?php

namespace App\Tests\CoreBundle\Controller;

use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The addresses of the folders and files of the file managers (file-manager/address.js), opened from outside: the page
 * of the site answers to every one of them, whatever the names in it, and only to who has the role. Who is not logged
 * in goes through the login and lands on the link, not on the home page.
 */
class FileManagerLinksTest extends WebTestCase
{
    use WithoutDatabaseClientTrait;

    /**
     * @return iterable<string, array{string, string, string}> host parameter, role, page of the file manager
     */
    public static function pages(): iterable
    {
        yield 'books' => ['books.domain_name', 'ROLE_USER_BOOKS', '/libraries/1/files'];
        yield 'anime, series' => ['anime.domain_name', 'ROLE_USER_ANIME', '/files/series'];
        yield 'anime, films' => ['anime.domain_name', 'ROLE_USER_ANIME', '/files/films'];
        yield 'manga' => ['manga.domain_name', 'ROLE_USER_MANGA', '/libraries/1/files'];
        yield 'videos' => ['videos.domain_name', 'ROLE_USER_VIDEOS', '/files'];
    }

    /**
     * @return list<string> what address.js writes after the page of the file manager
     */
    private static function folders(): array
    {
        $names = [
            'Some Show', 'What? #1 100% + & "é"', 'フォルダ', 'x.mp4', 'index.html', 'I see.. Dragon', '%2F', 'a%20b',
            'api', 'login', 'Suzume (2022)', 'Vol.', ';=@:$,', 'back\\slash',
        ];

        return [
            '',
            ...array_map(static fn (string $name): string => '/'.rawurlencode($name), $names),
            '/api/'.rawurlencode('Season 1').'/files',
            // Caddy refuses a path with ".php"
            '?path=/old.php/x',
        ];
    }

    #[DataProvider('pages')]
    public function testEveryFolderAndFileOpensThePageOfItsSite(string $hostParameter, string $role, string $page): void
    {
        $client = $this->createClientWithoutDatabase();
        $this->logIn($client, $this->createUser([$role]));

        foreach (self::folders() as $folder) {
            foreach (['', 'file='.rawurlencode('a+b & c?.mkv')] as $file) {
                $address = $page.$folder.($file === '' ? '' : (str_contains($folder, '?') ? '&' : '?').$file);
                $client->request('GET', self::url($hostParameter, $address));

                self::assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode(), $address);
                self::assertSame(strtok($hostParameter, '.').'_index', $client->getRequest()->attributes->get('_route'), $address);
            }
        }
    }

    #[DataProvider('pages')]
    public function testALinkGivesNoAccess(string $hostParameter, string $role, string $page): void
    {
        $client = $this->createClientWithoutDatabase();
        $this->logIn($client, $this->createUser(['ROLE_USER']));

        $client->request('GET', self::url($hostParameter, $page.'/Some%20Show?file=ep%201.mkv'));

        self::assertResponseRedirects();
        self::assertStringEndsWith('/login', (string) $client->getResponse()->headers->get('Location'));
    }

    #[DataProvider('pages')]
    public function testTheLoginLeadsBackToTheLink(string $hostParameter, string $role, string $page): void
    {
        $client = $this->createClientWithoutDatabase();
        $link = self::url($hostParameter, $page.'/What%3F%20%231%20100%25/Suzume%20%282022%29?file=a%2Bb%20%26%20c%3F.mkv');

        $client->request('GET', $link);

        self::assertResponseRedirects();
        self::assertStringEndsWith('/login', (string) $client->getResponse()->headers->get('Location'));
        // Where the form login goes next
        self::assertSame($link, $client->getRequest()->getSession()->get('_security.main.target_path'));
    }
}
