<?php

namespace App\BooksBundle\Service\Editor\EpubCheck;

use App\BooksBundle\Exception\EpubCheckException;
use App\BooksBundle\Model\EpubCheck\EpubCheckReport;

/**
 * Runs EPUBCheck on an .epub file (README §6.13). JavaEpubCheckRunner runs the jar installed on the server; the tests
 * replace it with a fake, so they never need Java.
 */
interface EpubCheckRunnerInterface
{
    /**
     * Whether EPUBCheck can run on this server: its jar and Java are installed where the configuration says.
     */
    public function isAvailable(): bool;

    /**
     * Checks an .epub file. A book with errors gives a report as usual: only a run without a report is an exception.
     *
     * @throws EpubCheckException EPUBCheck or Java missing, the run beyond its time (EpubCheckTimeoutException), Java
     *                            out of memory, no readable report
     */
    public function check(string $epubPath): EpubCheckReport;
}
