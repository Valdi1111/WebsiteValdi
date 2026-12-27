<?php

namespace App\BooksBundle\Service;

use App\BooksBundle\Entity\BookNote;

/**
 * Notes as a Markdown document: a heading for each book, each highlight as a quote with the comment below it.
 */
class BookNoteMarkdown
{
    /**
     * @param list<array{book: array{title: string, creator: ?string}, notes: list<BookNote>}> $groups BookNoteList
     */
    public function write(array $groups): string
    {
        $blocks = [];
        foreach ($groups as ['book' => $book, 'notes' => $notes]) {
            $blocks[] = '# ' . self::line($book['title']);
            if ((string) $book['creator'] !== '') {
                $blocks[] = self::line($book['creator']);
            }
            $chapter = null;
            foreach ($notes as $note) {
                if ((string) $note->getChapter() !== '' && $note->getChapter() !== $chapter) {
                    $chapter = $note->getChapter();
                    $blocks[] = '**' . self::line($chapter) . '**';
                }
                $quote = array_map(self::line(...), self::paragraphs((string) $note->getText()));
                if ($quote !== []) {
                    $blocks[] = '> ' . implode("\n>\n> ", $quote);
                }
                foreach (self::paragraphs((string) $note->getNote()) as $paragraph) {
                    // Two spaces at the end keep the line breaks of the comment
                    $blocks[] = implode("  \n", array_map(self::line(...), preg_split('/\R/u', $paragraph)));
                }
            }
        }

        return $blocks === [] ? '' : implode("\n\n", $blocks) . "\n";
    }

    /**
     * @return list<string>
     */
    private static function paragraphs(string $text): array
    {
        return array_values(array_filter(array_map(trim(...), preg_split('/(?:\h*\R){2,}/u', $text)), static fn (string $paragraph): bool => $paragraph !== ''));
    }

    /**
     * On one line, with the characters escaped that Markdown would read as its own ("<Skill>" would vanish as a tag)
     */
    private static function line(string $text): string
    {
        $text = preg_replace('/\s+/u', ' ', trim($text));

        return preg_replace(['/[\\\\`*_~\[\]<>]/', '/^(\d*)([#+.)-])/'], ['\\\\$0', '$1\\\\$2'], $text);
    }
}
