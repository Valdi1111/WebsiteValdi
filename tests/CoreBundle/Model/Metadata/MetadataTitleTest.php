<?php

namespace App\Tests\CoreBundle\Model\Metadata;

use App\CoreBundle\Model\Metadata\MetadataTitle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MetadataTitleTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sameTitles(): iterable
    {
        yield 'what a folder cannot have' => ['Re:Zero', 'Re Zero'];
        yield 'the apostrophes' => ['Frieren: Beyond Journey’s End', "frieren - beyond journey's end"];
        yield 'the accents' => ['Sōsō no Frieren', 'Soso no Frieren'];
        yield 'an ampersand' => ['Spice & Wolf', 'Spice and Wolf'];
        yield 'a cross' => ['SPY×FAMILY', 'Spy x Family'];
        yield 'wide letters' => ['ＯＮＥ ＰＩＥＣＥ', 'One_Piece'];
        yield 'accents in one or two characters' => ["Caf\u{E9}", "Cafe\u{301}"];
    }

    #[DataProvider('sameTitles')]
    public function testTheSameTitle(string $title, string $other): void
    {
        $this->assertSame(MetadataTitle::normalize($title), MetadataTitle::normalize($other));
    }

    public function testOtherTitles(): void
    {
        $this->assertNotSame(MetadataTitle::normalize('Solo Leveling'), MetadataTitle::normalize('Solo Leveling: Ragnarok'));
        $this->assertNotSame(MetadataTitle::normalize('はは'), MetadataTitle::normalize('ばば'), 'These marks make another letter');
        $this->assertSame('', MetadataTitle::normalize('...!'));
    }

    public function testWhatToSearch(): void
    {
        $this->assertSame('Solo Leveling', MetadataTitle::searchText('Solo_Leveling (2018) [Digital]'));
        $this->assertSame('[Oshi no Ko]', MetadataTitle::searchText('[Oshi no Ko]'), 'There is nothing else');
    }
}
