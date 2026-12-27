<?php

namespace App\Tests\AnimeBundle\Service\Downloader;

use App\AnimeBundle\Exception\DownloadCancelledException;
use App\AnimeBundle\Service\Downloader\CancellableProcess;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * A real process that is stopped when it is cancelled, also while it prints nothing.
 */
class CancellableProcessTest extends TestCase
{
    public function testItRunsToItsEndWhenNobodyCancels(): void
    {
        $process = new CancellableProcess(['sh', '-c', 'echo done'], static fn(): bool => false);

        self::assertSame(0, $process->run());
        self::assertSame("done\n", $process->getOutput());
    }

    #[TestWith(['exec sleep 30'])]
    #[TestWith(['trap "" INT; sleep 30'])]
    public function testItIsStoppedWithoutWaitingForItsOutput(string $script): void
    {
        $process = new CancellableProcess(['sh', '-c', $script], static fn(): bool => true);
        $start = microtime(true);

        try {
            $process->run();
            self::fail('A cancelled process must not look finished');
        } catch (DownloadCancelledException) {
        }

        self::assertFalse($process->isRunning());
        self::assertLessThan(10, microtime(true) - $start);
    }
}
