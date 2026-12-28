<?php

namespace App\CoreBundle\DependencyInjection;

use Symfony\Component\Process\Process;

/**
 * The version of the site: the release tag of the checked out code, for the parameter core.app_version.
 *
 * Read while the container is built, which every deploy does after its git reset.
 */
final class AppVersion
{
    /**
     * @return string|null e.g. "v2.18.0"; null without git or without tags (CI)
     */
    public static function read(string $projectDir): ?string
    {
        // Git refuses a folder of another user, and PHP-FPM can be the one that builds the container
        $process = new Process(['git', '-c', 'safe.directory='.$projectDir, 'describe', '--tags', '--abbrev=0'], $projectDir);
        $process->run();
        $version = trim($process->getOutput());

        return $process->isSuccessful() && $version !== '' ? $version : null;
    }
}
