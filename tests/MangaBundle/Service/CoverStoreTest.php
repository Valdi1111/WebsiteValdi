<?php

namespace App\Tests\MangaBundle\Service;

use App\MangaBundle\Service\CoverStore;
use App\MangaBundle\Service\PartCache;
use App\Tests\MangaBundle\MetadataTestTrait;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

/**
 * The covers that are stored, and what removes them (PartCache).
 */
class CoverStoreTest extends TestCase
{
    use MetadataTestTrait;

    private const string A = 'aaaaaaaaaaaaaaaa';
    private const string B = 'bbbbbbbbbbbbbbbb';

    public function testOnlyTheVersionThatStaysIsLeft(): void
    {
        $store = $this->filledStore();

        $store->clean('parts/1', self::B);

        $this->assertSame(['parts/1/' . self::B, 'parts/12/' . self::A, 'series/1/' . self::A], $this->storedCovers());
        $this->assertSame(['parts/1/' . self::A], $this->forgotten);
        $this->assertSame('b', $store->read('parts/1/' . self::B));
        $this->assertNull($store->read('parts/1/' . self::A));
    }

    public function testTheVersionOfAnImage(): void
    {
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/', CoverStore::version('image'));
        $this->assertNotSame(CoverStore::version('image'), CoverStore::version('other'));
    }

    public function testAFileThatChangedKeepsItsChosenCover(): void
    {
        $store = $this->filledStore();
        $sizes = new ArrayAdapter();
        $sizes->save($sizes->getItem('1')->set('sizes'));

        new PartCache($this->cacheManager(), $sizes, $store)->forget([1]);

        $this->assertCount(4, $this->storedCovers());
        $this->assertSame(['1'], $this->forgotten, 'Its first page');
        $this->assertFalse($sizes->hasItem('1'));
    }

    public function testWhatIsDeletedLeavesNothing(): void
    {
        $cache = new PartCache($this->cacheManager(), new ArrayAdapter(), $this->filledStore());

        $cache->remove([1, 2]);
        $this->assertSame(['parts/12/' . self::A, 'series/1/' . self::A], $this->storedCovers());
        $this->assertSame(['1', '2', 'parts/1', 'parts/2'], $this->forgotten);

        $cache->removeSeries([1]);
        $this->assertSame(['parts/12/' . self::A], $this->storedCovers());
    }

    private function filledStore(): CoverStore
    {
        $store = $this->coverStore();
        foreach (['parts/1/' . self::A => 'a', 'parts/1/' . self::B => 'b', 'parts/12/' . self::A => 'a', 'series/1/' . self::A => 'a'] as $path => $content) {
            $store->write($path, $content);
        }

        return $store;
    }
}
