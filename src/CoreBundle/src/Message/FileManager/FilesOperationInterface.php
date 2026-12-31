<?php

namespace App\CoreBundle\Message\FileManager;

use App\CoreBundle\Model\Activity\ActivitySite;

/**
 * An operation of a file manager on the worker of "files_async", with what the panel needs to show it
 * (FilesOperationProgress).
 */
interface FilesOperationInterface
{
    /** The one of its run */
    public string $id { get; }

    /** Whose panel shows it */
    public ActivitySite $site { get; }

    /** @var array{id: int, name: string}|null the one the file manager is of */
    public ?array $library { get; }

    /** The page of the file manager ("/files") */
    public string $address { get; }
}
