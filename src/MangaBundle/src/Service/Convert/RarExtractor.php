<?php

namespace App\MangaBundle\Service\Convert;

use App\MangaBundle\Exception\MangaException;
use Symfony\Component\Process\Exception\ExceptionInterface as ProcessException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Extracts a RAR archive with the `unrar` program:
 *
 *     unrar x -p- -y -idq -- archive.rar pages/
 *
 * -p- asks for no password, -y for nothing else, and -idq prints only the errors.
 */
class RarExtractor
{
    private const int WRONG_PASSWORD = 11;

    public function __construct(
        /** Looked up in PATH, or a path */
        private readonly string $program = 'unrar',
        /** Seconds */
        private readonly int    $timeout = 600,
    ) {
    }

    /**
     * @throws MangaException when the program is not installed
     */
    public function assertInstalled(): void
    {
        $this->find();
    }

    /**
     * @param string $archive an absolute path, without "*" and "?", which the program would look for as a pattern
     * @param string $folder  an empty one, that gets the files
     *
     * @throws MangaException
     */
    public function extract(string $archive, string $folder): void
    {
        $process = new Process(
            [$this->find(), 'x', '-p-', '-y', '-idq', '--', $archive, $folder . '/'],
            // The names of the files in UTF-8, also when the worker runs without a locale
            env: ['LC_ALL' => 'C.UTF-8'],
            timeout: $this->timeout,
        );
        try {
            $process->run();
        } catch (ProcessTimedOutException $e) {
            throw MangaException::unreadable(sprintf('Its extraction took more than %d seconds, and was stopped.', $this->timeout), $e);
        } catch (ProcessException $e) {
            throw MangaException::unreadable('The program "unrar" could not run.', $e);
        }
        if (!$process->isSuccessful()) {
            throw MangaException::unreadable(match ($process->getExitCode()) {
                self::WRONG_PASSWORD => 'The archive is protected by a password.',
                default => sprintf('The archive is damaged, or cannot be extracted (unrar ended with the code %d).', $process->getExitCode()),
            });
        }
    }

    private function find(): string
    {
        $program = str_contains($this->program, '/')
            ? (is_file($this->program) && is_executable($this->program) ? $this->program : null)
            : new ExecutableFinder()->find($this->program, extraDirs: ['/usr/local/bin', '/usr/bin']);

        return $program ?? throw MangaException::unreadable('The program "unrar" is not installed on the server: a .cbr cannot be converted without it.');
    }
}
