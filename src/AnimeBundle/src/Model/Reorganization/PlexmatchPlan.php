<?php

namespace App\AnimeBundle\Model\Reorganization;

use Symfony\Component\Filesystem\Path;

/**
 * The ".plexmatch" of the series folder (the parent of the season folder) in a season folder operation.
 */
readonly class PlexmatchPlan
{
    /** The file does not exist: it is created */
    public const string ACTION_CREATE = 'create';
    /** It exists with the same title, or with another one that is not replaced: left as it is */
    public const string ACTION_KEEP = 'keep';
    /** It exists with another title and the user asked to replace it */
    public const string ACTION_REPLACE = 'replace';
    /** No title to write (writing turned off, or no season 1 found) */
    public const string ACTION_SKIP = 'skip';
    /** The season folder has no series folder above it (it is at the library root or in the temp folder) */
    public const string ACTION_UNAVAILABLE = 'unavailable';

    public const string FILE_NAME = '.plexmatch';

    /**
     * The series folder whose ".plexmatch" belongs to the season folder (its parent), or null when there is none: the
     * season folder is at the library root, or inside the temp folder.
     */
    public static function seriesFolderOf(string $seasonFolder, string $tempFolder): ?string
    {
        $seriesFolder = Path::getDirectory($seasonFolder);
        if ($seriesFolder === '' || $seriesFolder === '/' || Path::isBasePath($tempFolder, $seriesFolder)) {
            return null;
        }

        return $seriesFolder;
    }

    public function __construct(
        private string  $folder,
        private string  $action,
        private ?string $existing,
        private ?string $proposed,
        private ?string $reason = null,
    ) {
    }

    public function getFolder(): string
    {
        return $this->folder;
    }

    public function getAction(): string
    {
        return $this->action;
    }

    public function getExisting(): ?string
    {
        return $this->existing;
    }

    public function getProposed(): ?string
    {
        return $this->proposed;
    }

    public function writes(): bool
    {
        return $this->action === self::ACTION_CREATE || $this->action === self::ACTION_REPLACE;
    }

    /**
     * @return array{folder: string, path: string, action: string, existing: ?string, proposed: ?string, reason: ?string}
     */
    public function toArray(): array
    {
        return [
            'folder' => $this->folder,
            'path' => rtrim($this->folder, '/') . '/' . self::FILE_NAME,
            'action' => $this->action,
            'existing' => $this->existing,
            'proposed' => $this->proposed,
            'reason' => $this->reason,
        ];
    }
}
