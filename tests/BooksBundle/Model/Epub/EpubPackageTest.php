<?php

namespace App\Tests\BooksBundle\Model\Epub;

use App\BooksBundle\Model\Epub\EpubArchive;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Paths inside the archive: resolveHref() (URL-decoding, fragment and query removed, "." and ".." applied without
 * leaving the archive, a leading "/" as its root), dirname(), and the package EpubPackageReader builds from a real
 * file (version, unique-identifier, manifest paths resolved against the folder of the package document, guide).
 */
class EpubPackageTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function hrefs(): iterable
    {
        yield 'relative to the folder' => ['OEBPS', 'Images/a.jpg', 'OEBPS/Images/a.jpg'];
        yield 'root folder' => ['', 'Images/a.jpg', 'Images/a.jpg'];
        yield 'parent folder' => ['OEBPS/Text', '../Images/a.jpg', 'OEBPS/Images/a.jpg'];
        yield 'fragment' => ['OEBPS', 'Text/cover.xhtml#top', 'OEBPS/Text/cover.xhtml'];
        yield 'query' => ['OEBPS', 'a.jpg?v=2#x', 'OEBPS/a.jpg'];
        yield 'URL-encoded' => ['OEBPS', 'My%20Cover%20%231.jpg', 'OEBPS/My Cover #1.jpg'];
        yield 'encoded UTF-8' => ['OEBPS', '%E8%A1%A8%E7%B4%99.jpg', 'OEBPS/表紙.jpg'];
        yield 'leading slash is the archive root' => ['OEBPS/Text', '/Images/a.jpg', 'Images/a.jpg'];
        yield 'dot segments and doubled slashes' => ['OEBPS', './Images//./a.jpg', 'OEBPS/Images/a.jpg'];
        yield 'cannot leave the archive' => ['OEBPS', '../../../etc/passwd', 'etc/passwd'];
        yield 'surrounding whitespace' => ['OEBPS', "  a.jpg\n", 'OEBPS/a.jpg'];
        yield 'folder with slashes around' => ['/OEBPS/Text/', 'a.xhtml', 'OEBPS/Text/a.xhtml'];
        yield 'only a fragment' => ['OEBPS', '#top', 'OEBPS'];
    }

    #[DataProvider('hrefs')]
    public function testResolveHref(string $baseDir, string $href, string $expected): void
    {
        $this->assertSame($expected, EpubPackage::resolveHref($baseDir, $href));
    }

    public function testDirname(): void
    {
        $this->assertSame('OEBPS/Text', EpubPackage::dirname('OEBPS/Text/cover.xhtml'));
        $this->assertSame('OEBPS', EpubPackage::dirname('OEBPS/content.opf'));
        $this->assertSame('', EpubPackage::dirname('content.opf'));
    }

    public function testThePackageReadFromAFile(): void
    {
        $fixture = new EpubFixture();
        try {
            $archive = EpubArchive::open($fixture->create(EpubFixture::opf(
                '<dc:title>Package</dc:title>',
                <<<XML
                    <item id="img" href="Images/My%20Front.jpg" media-type="IMAGE/JPEG" properties=" cover-image
                        svg "/>
                    <item id="page" href="../shared/page.xhtml" media-type="application/xhtml+xml"/>
                    <item id="" href="skipped.xhtml" media-type="application/xhtml+xml"/>
                    <item id="no-href" media-type="application/xhtml+xml"/>
                    XML,
                '<reference type="Cover" href="Text/cover.xhtml"/><reference type="cover" href="Text/second.xhtml"/><reference type="toc" href="toc.xhtml"/>',
                version: ' 3.0 ',
                attributes: 'unique-identifier="pub-id"',
            ), opfPath: 'EPUB/pkg/content.opf'));
            $package = (new EpubPackageReader())->read($archive);
            $archive->close();
        } finally {
            $fixture->cleanup();
        }

        $this->assertSame('EPUB/pkg/content.opf', $package->opfPath);
        $this->assertSame('EPUB/pkg', $package->getOpfDir());
        $this->assertSame('3.0', $package->version);
        $this->assertTrue($package->isEpub3());
        $this->assertSame('pub-id', $package->uniqueIdentifierId);
        $this->assertNotNull($package->metadata);
        $this->assertSame(['img', 'page'], array_keys($package->manifest), 'Items without an id or an href are skipped');
        $this->assertSame([
            'id' => 'img',
            'href' => 'Images/My%20Front.jpg',
            'path' => 'EPUB/pkg/Images/My Front.jpg',
            'media_type' => 'image/jpeg',
            'properties' => ['cover-image', 'svg'],
        ], $package->manifest['img']);
        $this->assertSame('EPUB/shared/page.xhtml', $package->manifest['page']['path']);
        $this->assertSame([], $package->manifest['page']['properties']);
        $this->assertSame(['cover' => 'Text/cover.xhtml', 'toc' => 'toc.xhtml'], $package->guide, 'Lower-cased types, the first reference of a type');

        $this->assertSame('img', $package->findItemByPath('epub/PKG/images/my front.JPG')['id'] ?? null, 'Whatever the letter case');
        $this->assertNull($package->findItemByPath('EPUB/pkg/Images/other.jpg'));
    }

    public function testAnEpub2PackageAtTheRoot(): void
    {
        $fixture = new EpubFixture();
        try {
            $archive = EpubArchive::open($fixture->create(EpubFixture::opf(version: '2.0'), opfPath: 'content.opf'));
            $package = (new EpubPackageReader())->read($archive);
            $archive->close();
        } finally {
            $fixture->cleanup();
        }

        $this->assertSame('', $package->getOpfDir());
        $this->assertFalse($package->isEpub3());
        $this->assertSame('', $package->uniqueIdentifierId);
        $this->assertSame([], $package->manifest);
        $this->assertSame([], $package->guide);
    }
}
