<?php

namespace App\Tests\AnimeBundle\Service;

use App\AnimeBundle\Model\Library\Library;
use App\AnimeBundle\Service\Library\LibraryRoots;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * ANIME_FILM_FOLDER is optional: the container builds without it (no films library) and with it (the films library
 * at that folder). The value is read when LibraryRoots is created, so each case boots its own kernel.
 */
class AnimeFilmLibraryConfigTest extends KernelTestCase
{
    private mixed $previous = null;

    protected function setUp(): void
    {
        $this->previous = $_SERVER['ANIME_FILM_FOLDER'] ?? null;
    }

    protected function tearDown(): void
    {
        if ($this->previous === null) {
            unset($_SERVER['ANIME_FILM_FOLDER'], $_ENV['ANIME_FILM_FOLDER']);
        } else {
            $_SERVER['ANIME_FILM_FOLDER'] = $_ENV['ANIME_FILM_FOLDER'] = $this->previous;
        }
        parent::tearDown();
    }

    public function testWithoutTheVariableThereIsNoFilmsLibrary(): void
    {
        $_SERVER['ANIME_FILM_FOLDER'] = $_ENV['ANIME_FILM_FOLDER'] = '';
        self::bootKernel();

        $roots = static::getContainer()->get(LibraryRoots::class);

        self::assertSame([Library::series], $roots->enabled());
    }

    public function testWithTheVariableTheFilmsLibraryIsThere(): void
    {
        $_SERVER['ANIME_FILM_FOLDER'] = $_ENV['ANIME_FILM_FOLDER'] = '/srv/Anime Film';
        self::bootKernel();

        $roots = static::getContainer()->get(LibraryRoots::class);

        self::assertSame([Library::series, Library::films], $roots->enabled());
        self::assertSame('/srv/Anime Film', $roots->root(Library::films));
    }
}
