<?php

namespace App\BooksBundle\Service\Editor;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubText;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;

/**
 * The well-formedness of the files of a book open in the editor, and Mend (BooksBundle README §6.9):
 * - problems(): every XML-based text file of the working copy checked (XmlWellFormednessChecker), plus a few
 *   checks of the package document (a manifest item without its file, a spine itemref or the NCX of the spine
 *   naming no manifest item);
 * - mendPreview(): what Mend would make of the XHTML files that are not well-formed, without writing anything;
 * - mend(): Mend made again on the server and written (BookEditor::change()), only for the files that are still
 *   the ones the preview showed.
 *
 * A file whose bytes are not UTF-8 is not checked nor mended (the editor shows it read-only): it is reported as
 * skipped. A file that is well-formed is never rewritten.
 */
class BookWellFormedness
{
    public function __construct(
        private readonly BookEditor               $editor,
        private readonly XmlWellFormednessChecker $checker,
        private readonly XhtmlMender              $mender,
    ) {
    }

    /**
     * The problems of the whole book, in the order of the Book Browser's Text group (spine first), then zip order.
     *
     * @return array{
     *     problems: list<array{path: string, line: ?int, column: ?int, severity: string, message: string, source: string}>,
     *     checked: int,
     *     not_well_formed: list<array{path: string, etag: string, mendable: bool}>,
     *     skipped: list<array{path: string, reason: string}>
     * } etag: the sha1 of the file that was checked; mendable: an XHTML file, which Mend may repair
     *
     * @throws EditorNotFoundException when the book is not open in the editor
     */
    public function problems(Book $book): array
    {
        return $this->editor->inspect($book, function (EpubWorkingCopy $copy, ?EpubPackage $package): array {
            $problems = [];
            $notWellFormed = [];
            $skipped = [];
            $checked = 0;
            foreach ($this->xmlEntries($copy, $package) as $name) {
                $file = $this->readText($copy, $name);
                if (is_string($file)) {
                    $skipped[] = ['path' => $name, 'reason' => $file];
                    continue;
                }
                ++$checked;
                $result = $this->checker->check($file['text']->text);
                foreach ($result['problems'] as $problem) {
                    $problems[] = ['path' => $name] + $problem + ['source' => 'XML'];
                }
                if (!$result['well_formed']) {
                    $notWellFormed[] = ['path' => $name, 'etag' => $file['etag'], 'mendable' => XmlWellFormednessChecker::isXhtmlEntry($name, $package)];
                }
            }
            if ($package !== null) {
                array_push($problems, ...$this->packageProblems($copy, $package));
            }

            return ['problems' => $problems, 'checked' => $checked, 'not_well_formed' => $notWellFormed, 'skipped' => $skipped];
        });
    }

    /**
     * What Mend would make of XHTML files, nothing written: the files given, or every XHTML file that is not
     * well-formed. A file that is well-formed, not XHTML, not UTF-8, or that Mend cannot make well-formed comes back
     * in skipped with the reason.
     *
     * @param list<string>|null $paths
     *
     * @return array{files: list<array{path: string, etag: string, original: string, mended: string}>, skipped: list<array{path: string, reason: string}>}
     *   original and mended as the editor shows them ("\n" line breaks, no byte order mark); etag: the sha1 of the
     *   file the preview was made from, to give back to mend()
     *
     * @throws EditorNotFoundException when the book is not open in the editor
     */
    public function mendPreview(Book $book, ?array $paths = null): array
    {
        return $this->editor->inspect($book, function (EpubWorkingCopy $copy, ?EpubPackage $package) use ($paths): array {
            $files = [];
            $skipped = [];
            $names = $paths === null ? $this->xmlEntries($copy, $package) : $paths;
            foreach ($names as $path) {
                $name = $copy->resolve($path);
                if ($name === null) {
                    $skipped[] = ['path' => $path, 'reason' => 'The book has no such file.'];
                    continue;
                }
                $mended = $this->mendFile($copy, $package, $name, quiet: $paths === null);
                if (is_string($mended)) {
                    $skipped[] = ['path' => $name, 'reason' => $mended];
                } elseif ($mended !== null) {
                    $files[] = ['path' => $name, 'etag' => $mended['etag'], 'original' => $mended['text']->text, 'mended' => $mended['mended']];
                }
            }

            return ['files' => $files, 'skipped' => $skipped];
        });
    }

    /**
     * Mend, written: each file is mended again on the server and written only if it is still the one the preview
     * was made from (its sha1). The editor's tabs are flushed before (runChange on the page), so a file changed
     * since the preview was changed by the user: it is skipped, to be previewed again.
     *
     * @param list<array{path: string, etag: string}> $files
     *
     * @return array{result: array{mended: list<string>, skipped: list<array{path: string, reason: string}>}, changed: list<array{path: string, etag: string}>, state: array}
     *
     * @throws EditorNotFoundException when the book is not open in the editor
     */
    public function mend(Book $book, array $files): array
    {
        return $this->editor->change($book, 'mend', function (EpubWorkingCopy $copy, ?EpubPackage $package) use ($files): array {
            $mendedNames = [];
            $skipped = [];
            foreach ($files as ['path' => $path, 'etag' => $etag]) {
                $name = $copy->resolve($path);
                if ($name === null) {
                    $skipped[] = ['path' => $path, 'reason' => 'The book has no such file.'];
                    continue;
                }
                $mended = $this->mendFile($copy, $package, $name, quiet: false);
                if (is_string($mended)) {
                    $skipped[] = ['path' => $name, 'reason' => $mended];
                } elseif ($mended === null) {
                    continue;
                } elseif ($mended['etag'] !== $etag) {
                    $skipped[] = ['path' => $name, 'reason' => 'The file changed since Mend was previewed: preview it again.'];
                } else {
                    $copy->write($name, $mended['text']->encode($mended['mended']));
                    $mendedNames[] = $name;
                }
            }

            return ['mended' => $mendedNames, 'skipped' => $skipped];
        });
    }

    /**
     * Mend of one file of the working copy: its text, its sha1 and the mended text; a string telling why it cannot
     * be mended; or null when there is nothing to tell ($quiet, when every file of the book is looked at: a file
     * that is not XHTML, that is well-formed, or that has no text to check).
     *
     * @return array{text: EpubText, etag: string, mended: string}|string|null
     */
    private function mendFile(EpubWorkingCopy $copy, ?EpubPackage $package, string $name, bool $quiet): array|string|null
    {
        if (!XmlWellFormednessChecker::isXhtmlEntry($name, $package)) {
            return $quiet ? null : 'Mend repairs XHTML files only.';
        }
        $file = $this->readText($copy, $name);
        if (is_string($file)) {
            return $quiet ? null : $file;
        }
        if ($this->checker->check($file['text']->text)['well_formed']) {
            return $quiet ? null : 'The file is well-formed: Mend leaves it as it is.';
        }
        $unsupported = $this->mender->unsupported($file['text']->text);
        if ($unsupported !== null) {
            return $unsupported;
        }
        $mended = $this->mender->mend($file['text']->text);
        $check = $this->checker->check($mended);
        if (!$check['well_formed']) {
            $first = $check['problems'][0] ?? null;

            return 'Mend cannot make it well-formed' . ($first !== null ? sprintf(': %s (line %d of the mended text).', $first['message'], $first['line']) : '.');
        }

        return ['text' => $file['text'], 'etag' => $file['etag'], 'mended' => $mended];
    }

    /**
     * The text of a file and the sha1 of its bytes, or why it has none.
     *
     * @return array{text: EpubText, etag: string}|string
     */
    private function readText(EpubWorkingCopy $copy, string $name): array|string
    {
        try {
            $bytes = $copy->read($name);
        } catch (EpubReadException $e) {
            return $e->getMessage();
        }
        if ($bytes === null) {
            return 'The file is missing from the working copy.';
        }
        $text = EpubText::decode($bytes);

        return $text === null ? 'Not UTF-8: the editor leaves it as it is.' : ['text' => $text, 'etag' => sha1($bytes)];
    }

    /**
     * The XML-based text files of the working copy: those of the spine in its order, then the others in zip order.
     *
     * @return list<string>
     */
    private function xmlEntries(EpubWorkingCopy $copy, ?EpubPackage $package): array
    {
        $order = [];
        foreach ($package?->spine ?? [] as $index => $itemref) {
            $path = $package->manifest[$itemref['idref']]['path'] ?? null;
            if ($path !== null && ($name = $copy->resolve($path)) !== null) {
                $order[$name] ??= $index;
            }
        }
        $names = [];
        foreach ($copy->getEntries() as $position => $entry) {
            if (XmlWellFormednessChecker::isXmlEntry($entry['name'], $package)) {
                $names[$entry['name']] = [$order[$entry['name']] ?? PHP_INT_MAX, $position];
            }
        }
        asort($names);

        return array_keys($names);
    }

    /**
     * Problems of the package document that fall out of what is already parsed: a manifest item without its file,
     * a spine itemref or a spine "toc" naming no manifest item. At the line of the element (libxml's, from the
     * package's own parse), without a column.
     *
     * @return list<array{path: string, line: ?int, column: ?int, severity: string, message: string, source: string}>
     */
    private function packageProblems(EpubWorkingCopy $copy, EpubPackage $package): array
    {
        $problems = [];
        $problem = static fn (?\DOMElement $element, string $message): array => [
            'path' => $package->opfPath,
            'line' => $element?->getLineNo() ?: null,
            'column' => null,
            'severity' => 'error',
            'message' => $message,
            'source' => 'package',
        ];
        $elements = static function (string $path) use ($package): array {
            $found = [];
            foreach ($package->xpath->query($path) ?: [] as $element) {
                $found[] = $element;
            }

            return $found;
        };
        $root = '/*[local-name()="package"]';

        foreach ($elements($root . '/*[local-name()="manifest"]/*[local-name()="item"]') as $item) {
            $id = $item->getAttribute('id');
            $entry = $package->manifest[$id] ?? null;
            // A remote resource (EPUB 3 allows audio, video and fonts outside the book) has no file to find
            if ($entry === null || preg_match('/^[a-z][a-z0-9+.-]*:/i', $entry['href'])) {
                continue;
            }
            if ($copy->resolve($entry['path']) === null) {
                $problems[] = $problem($item, sprintf('The manifest item "%s" names "%s", which the book does not have.', $id, $entry['href']));
            }
        }
        foreach ($elements($root . '/*[local-name()="spine"]/*[local-name()="itemref"]') as $itemref) {
            $idref = $itemref->getAttribute('idref');
            if (!isset($package->manifest[$idref])) {
                $problems[] = $problem($itemref, sprintf('The spine names the item "%s", which the manifest does not have.', $idref));
            }
        }
        if ($package->spineTocId !== null && !isset($package->manifest[$package->spineTocId])) {
            $problems[] = $problem($elements($root . '/*[local-name()="spine"]')[0] ?? null, sprintf('The spine names "%s" as its NCX, which the manifest does not have.', $package->spineTocId));
        }

        return $problems;
    }
}
