<?php

namespace App\Tests\CoreBundle\Model\Metadata;

use App\CoreBundle\Model\Metadata\MetadataText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class MetadataTextTest extends TestCase
{
    /**
     * @return iterable<string, array{?string, ?string}>
     */
    public static function texts(): iterable
    {
        yield 'nothing' => [null, null];
        yield 'blank' => [" \r\n ", null];
        yield 'paragraphs' => ["One.  \r\n\r\n\r\n\r\nTwo.", "One.\n\nTwo."];
        yield 'a link' => ["A sequel to [Frieren: Beyond Journey's End](https://mangabaka.org/1995)!", "A sequel to Frieren: Beyond Journey's End!"];
        yield 'emphasis' => ['**Winner** of the *Grand Prize*, _twice_', 'Winner of the Grand Prize, twice'];
        yield 'emphasis on many lines' => ["*Notes:\n\\- First.\n\\- Second.*", "Notes:\n- First.\n- Second."];
        yield 'a line between two texts' => ["One.\n\n---\n\nTwo.", "One.\n\nTwo."];
        yield 'HTML' => ['One<br>Two &amp; <i>three</i>', "One\nTwo & three"];
        yield 'soft hyphens' => ["some\u{AD}how", 'somehow'];
        yield 'what only looks like it' => ['HP < 3 * 2, snake_case_name, 5 * 4', 'HP < 3 * 2, snake_case_name, 5 * 4'];
    }

    #[DataProvider('texts')]
    public function testPlainText(?string $text, ?string $plain): void
    {
        $this->assertSame($plain, MetadataText::plain($text));
    }
}
