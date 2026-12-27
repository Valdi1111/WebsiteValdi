<?php

namespace App\Tests\BooksBundle\Service;

use App\BooksBundle\Entity\BookNote;
use App\BooksBundle\Service\BookNoteMarkdown;
use PHPUnit\Framework\TestCase;

/**
 * The notes as a Markdown document: a heading for each book, the chapter when it changes, each highlight as a quote (a
 * paragraph for each one selected) with its comment, and the characters of the text that are Markdown escaped.
 */
class BookNoteMarkdownTest extends TestCase
{
    private static function note(?string $text, ?string $note = null, ?string $chapter = null): BookNote
    {
        return (new BookNote())->setText($text)->setNote($note)->setChapter($chapter);
    }

    public function testTheDocument(): void
    {
        $markdown = (new BookNoteMarkdown())->write([
            ['book' => ['title' => 'Saga, Vol. 1', 'creator' => 'A. Writer'], 'notes' => [
                self::note("First\n   line, wrapped", null, 'Chapter 1'),
                self::note("One paragraph\n\n\"S- Second\"", "My comment\non two lines\n\nand another", 'Chapter 1'),
                self::note('Later', '', 'Chapter 2'),
            ]],
            ['book' => ['title' => 'Other', 'creator' => null], 'notes' => [self::note(null, 'Only a comment')]],
        ]);

        $this->assertSame(<<<'MD'
            # Saga, Vol. 1

            A. Writer

            **Chapter 1**

            > First line, wrapped

            > One paragraph
            >
            > "S- Second"

            My comment  
            on two lines

            and another

            **Chapter 2**

            > Later

            # Other

            Only a comment

            MD, $markdown);
    }

    public function testTheTextIsNotReadAsMarkdown(): void
    {
        $markdown = (new BookNoteMarkdown())->write([['book' => ['title' => 'A_B', 'creator' => ''], 'notes' => [
            self::note('His skill <Banishing Shift> *that* [x] `y` C:\\', '# no heading'),
            self::note('- no list', "1. no list\n+ no list\n10 swords"),
            self::note('Farewell Brave ~Another Loss at Dawn~ ~~~~!!', "~~~\nmy comment"),
        ]]]);

        $this->assertSame(<<<'MD'
            # A\_B

            > His skill \<Banishing Shift\> \*that\* \[x\] \`y\` C:\\

            \# no heading

            > \- no list

            1\. no list  
            \+ no list  
            10 swords

            > Farewell Brave \~Another Loss at Dawn\~ \~\~\~\~!!

            \~\~\~  
            my comment

            MD, $markdown);
    }

    public function testNothing(): void
    {
        $this->assertSame('', (new BookNoteMarkdown())->write([]));
    }
}
