<?php

namespace App\CoreBundle\Flysystem;

use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\PathPrefixer;
use League\Flysystem\UnableToSetVisibility;
use League\Flysystem\UnixVisibility\VisibilityConverter;

/**
 * The local adapter for a folder shared by several users through a group (the "condivisi" shared folder of the
 * server: setgid folders, default ACLs; see docs/SERVER_SETUP_AND_DEPLOY.md).
 *
 * Flysystem sets the mode of a file after writing it when a visibility is configured, and only the owner of a file
 * (or root) may change its mode. The group lets PHP-FPM write a file that another user owns (copied over Samba, made
 * by hand), but its chmod() fails. Here that failure is not an error: the content is written, and the mode the owner
 * gave the file stays, with the folder's setgid and ACLs keeping it shared. A chmod() that fails on a file this
 * process owns, or on a missing file, still throws.
 */
class SharedFolderAdapter extends LocalFilesystemAdapter
{
    private readonly PathPrefixer $locationPrefixer;

    /**
     * @param int  $linkHandling     what listing a folder does with the symbolic links in it: DISALLOW_LINKS throws on
     *                               the first one, SKIP_LINKS leaves them out
     * @param bool $lazyRootCreation true: the root folder is created by the first write only, not here; reading never
     *                               makes an empty folder where a disk is not mounted
     */
    public function __construct(
        string               $location,
        ?VisibilityConverter $visibility = null,
        int                  $linkHandling = self::DISALLOW_LINKS,
        bool                 $lazyRootCreation = false,
    ) {
        parent::__construct($location, $visibility, linkHandling: $linkHandling, lazyRootCreation: $lazyRootCreation);
        $this->locationPrefixer = new PathPrefixer($location, DIRECTORY_SEPARATOR);
    }

    public function setVisibility(string $path, string $visibility): void
    {
        try {
            parent::setVisibility($path, $visibility);
        } catch (UnableToSetVisibility $e) {
            if (!$this->isOwnedByAnotherUser($this->locationPrefixer->prefixPath($path))) {
                throw $e;
            }
        }
    }

    /**
     * Whether the file exists and belongs to another user than the one of this process.
     */
    protected function isOwnedByAnotherUser(string $location): bool
    {
        clearstatcache(true, $location);
        $owner = @fileowner($location);

        return $owner !== false && function_exists('posix_geteuid') && $owner !== posix_geteuid();
    }
}
