<?php

namespace App\CoreBundle\Service\Library;

use App\CoreBundle\Exception\InvalidLibraryFolderException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Filesystem\Path;

/**
 * The folders of the server below which the admins of a site may add a library: an environment variable of the site, a
 * comma-separated list of absolute paths. A library gives its admins the file manager on its folder (read, write,
 * delete), so what can become one is decided on the server, not in the browser. Empty, the default, means that no
 * library can be added.
 *
 * A relative path has no meaning here and "/" would open the whole server: both are ignored (ignored()).
 *
 * A folder is compared as it is written first, so the answer for a folder outside the roots never tells whether it
 * exists, then with its links resolved, so a link below a root cannot lead out of it.
 *
 * Each site has its own service, a class that extends this one and gives it its variable.
 */
#[Exclude]
readonly class LibraryRoots
{
    /** @var list<string> as configured, in canonical form */
    private array $roots;

    /** @var list<string> as configured */
    private array $ignored;

    /**
     * @param list<string|null> $configured
     * @param string            $variable   name of the environment variable, for the admin who has to set it
     */
    public function __construct(array $configured, private string $variable)
    {
        $roots = [];
        $ignored = [];
        foreach ($configured as $entry) {
            $entry = trim((string) $entry);
            if ($entry === '') {
                continue;
            }
            $root = str_starts_with($entry, '/') ? Path::canonicalize($entry) : '';
            if ($root === '' || $root === '/') {
                $ignored[] = $entry;
            } else {
                $roots[] = $root;
            }
        }
        $this->roots = array_values(array_unique($roots));
        $this->ignored = $ignored;
    }

    /**
     * @return list<string> empty when no library can be added
     */
    public function roots(): array
    {
        return $this->roots;
    }

    /**
     * @return list<string> the entries of the variable that are not used
     */
    public function ignored(): array
    {
        return $this->ignored;
    }

    /**
     * The real path (links resolved) of a folder that may become a library: one of the roots or below one, existing
     * and readable.
     *
     * @throws InvalidLibraryFolderException
     */
    public function resolve(string $folder): string
    {
        if ($this->roots === []) {
            throw new InvalidLibraryFolderException(sprintf('No library can be added: %s lists no folder.', $this->variable));
        }
        $folder = trim($folder);
        if (!str_starts_with($folder, '/') || str_contains($folder, "\0")) {
            throw new InvalidLibraryFolderException('Write the whole path of the folder, starting with "/".');
        }
        $folder = Path::canonicalize($folder);
        $realRoots = $this->realRoots();
        if (!self::isBelow($folder, [...$this->roots, ...$realRoots])) {
            throw new InvalidLibraryFolderException('This folder is not inside one of the allowed folders.');
        }
        $real = realpath($folder);
        if ($real === false || !is_dir($real)) {
            throw new InvalidLibraryFolderException('This folder does not exist on the server.');
        }
        if (!self::isBelow($real, $realRoots)) {
            throw new InvalidLibraryFolderException('This folder is a link that leads out of the allowed folders.');
        }
        if (!is_readable($real) || !is_executable($real)) {
            throw new InvalidLibraryFolderException('The server cannot read this folder.');
        }

        return $real;
    }

    /**
     * The first-level folders of the roots, as foldersIn() lists them.
     *
     * @return list<string>
     */
    public function folders(): array
    {
        return self::sorted(array_merge(...array_map($this->children(...), $this->realRoots())));
    }

    /**
     * The folders right inside one that resolve() accepts, by name: only the ones it accepts too, without the hidden
     * ones.
     *
     * @return list<string>
     *
     * @throws InvalidLibraryFolderException when $folder itself is not accepted
     */
    public function foldersIn(string $folder): array
    {
        return self::sorted($this->children($this->resolve($folder)));
    }

    /**
     * @return list<string>
     */
    private function children(string $folder): array
    {
        $children = [];
        try {
            foreach (new \FilesystemIterator($folder, \FilesystemIterator::KEY_AS_FILENAME | \FilesystemIterator::SKIP_DOTS) as $name => $file) {
                // A name that is not UTF-8 cannot be sent as JSON
                if (str_starts_with($name, '.') || !mb_check_encoding($name, 'UTF-8') || !$file->isDir()) {
                    continue;
                }
                try {
                    $children[] = $this->resolve($file->getPathname());
                } catch (InvalidLibraryFolderException) {
                    // A link that leads out, or a folder the server cannot read (lost+found)
                }
            }
        } catch (\UnexpectedValueException) {
            // A folder that cannot be read has nothing to offer
        }

        return $children;
    }

    /**
     * @param list<string> $folders
     *
     * @return list<string> each folder once: a link and its target are the same one
     */
    private static function sorted(array $folders): array
    {
        $folders = array_unique($folders);
        natcasesort($folders);

        return array_values($folders);
    }

    /**
     * The roots that exist now, links resolved.
     *
     * @return list<string>
     */
    private function realRoots(): array
    {
        $real = array_map(realpath(...), $this->roots);

        // A root that is a link to "/" is "/"
        return array_values(array_filter($real, static fn (string|false $root): bool => $root !== false && $root !== '/'));
    }

    /**
     * @param list<string> $roots
     */
    private static function isBelow(string $folder, array $roots): bool
    {
        return array_any($roots, static fn (string $root): bool => Path::isBasePath($root, $folder));
    }
}
