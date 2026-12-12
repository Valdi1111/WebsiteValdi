<?php

namespace App\Tests\BooksBundle\Service\Editor\EpubCheck;

use App\BooksBundle\Model\EpubCheck\EpubCheckReport;
use App\BooksBundle\Service\Editor\EpubCheck\EpubCheckRunnerInterface;

/**
 * EPUBCheck for the tests: installed or not, and a check that does what the test says (return a report, throw, look
 * at the packed file, discard the working copy meanwhile...). Every checked path is recorded.
 */
final class FakeEpubCheckRunner implements EpubCheckRunnerInterface
{
    public bool $available = true;

    /** @var list<string> */
    public array $checked = [];

    /** @var \Closure(string): EpubCheckReport */
    public \Closure $onCheck;

    public function __construct()
    {
        $this->onCheck = fn (): EpubCheckReport => new EpubCheckReport('5.4.0', []);
    }

    public function isAvailable(): bool
    {
        return $this->available;
    }

    public function check(string $epubPath): EpubCheckReport
    {
        $this->checked[] = $epubPath;

        return ($this->onCheck)($epubPath);
    }
}
