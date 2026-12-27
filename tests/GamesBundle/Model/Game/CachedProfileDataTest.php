<?php

namespace App\Tests\GamesBundle\Model\Game;

use App\GamesBundle\Model\Game\CachedProfileData;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\LockRegistry;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The entries themselves are covered by the notes, check-in and endgames cache tests of the providers.
 */
class CachedProfileDataTest extends TestCase
{
    /**
     * The dashboard reads profile 1 of several providers at once, each with its own pool but the same key. The lock of
     * CacheInterface::get(), which only web requests use, is per key.
     */
    public function testDoesNotWaitForTheSameKeyOfAnotherProvider(): void
    {
        $lockFile = tempnam(sys_get_temp_dir(), 'lock');
        $previousFiles = LockRegistry::setFiles([$lockFile]);
        $pool = new FilesystemAdapter(directory: $lockFile . '.cache');
        $pool->setCallbackWrapper(LockRegistry::compute(...));
        // What the request of the other provider holds while its game API does not answer
        $other = fopen($lockFile, 'r+');
        flock($other, \LOCK_EX);

        try {
            $start = microtime(true);
            $entry = CachedProfileData::get($pool, 'notes_1', false, static fn (): array => [['stamina' => 120], true], null);

            $this->assertSame(['stamina' => 120], $entry['data']);
            $this->assertLessThan(5, microtime(true) - $start);
            $this->assertSame($entry, $pool->getItem('notes_1')->get());
        } finally {
            fclose($other);
            LockRegistry::setFiles($previousFiles);
            new Filesystem()->remove([$lockFile, $lockFile . '.cache']);
        }
    }
}
