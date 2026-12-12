<?php

namespace App\AnimeBundle\Service\Library;

use App\AnimeBundle\Model\Library\Library;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Path;

/**
 * The absolute folder of each library: ANIME_BASE_FOLDER for the series, ANIME_FILM_FOLDER for the films (optional:
 * empty means there is no films library, and the choice "Films library" is not offered).
 *
 * Every path of a record or of a season folder is relative to the root of its library: this is the one place that
 * turns (library, folder, name) into an absolute path.
 */
readonly class LibraryRoots
{
    private ?string $filmFolder;

    public function __construct(
        #[Autowire(param: 'anime.base_folder')]
        private string $baseFolder,
        #[Autowire(param: 'anime.film_folder')]
        ?string        $filmFolder = null,
    ) {
        $this->filmFolder = $filmFolder === null || trim($filmFolder) === '' ? null : $filmFolder;
    }

    public function isEnabled(Library $library): bool
    {
        return $library === Library::series || $this->filmFolder !== null;
    }

    /**
     * The libraries that exist: the series one always, the films one when ANIME_FILM_FOLDER is set.
     *
     * @return list<Library>
     */
    public function enabled(): array
    {
        return array_values(array_filter(Library::cases(), $this->isEnabled(...)));
    }

    /**
     * The absolute folder of a library, as configured (links are not resolved).
     *
     * @throws \LogicException for the films library when ANIME_FILM_FOLDER is not set
     */
    public function root(Library $library): string
    {
        return match ($library) {
            Library::series => $this->baseFolder,
            Library::films => $this->filmFolder ?? throw new \LogicException('The films library is not configured (ANIME_FILM_FOLDER is empty).'),
        };
    }

    /**
     * The absolute path of $folder (relative to the library, "/Show/Stagione 1"), or of $name inside it.
     *
     * @throws \LogicException for the films library when ANIME_FILM_FOLDER is not set
     */
    public function absolute(Library $library, string $folder, string $name = ''): string
    {
        return Path::join($this->root($library), $folder, $name);
    }

    /**
     * Whether the two libraries are on one filesystem right now (same device of both roots): a file moves between them
     * with link() + unlink() only then, never by copying. Null when there is no films library or a root cannot be read.
     * The device is read each time, never saved: a disk can get another device number after a reboot.
     */
    public function sameFilesystem(): ?bool
    {
        if ($this->filmFolder === null) {
            return null;
        }
        clearstatcache();
        $series = @stat($this->baseFolder);
        $films = @stat($this->filmFolder);
        if ($series === false || $films === false) {
            return null;
        }

        return $series['dev'] === $films['dev'];
    }
}
