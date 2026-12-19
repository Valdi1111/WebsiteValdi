<?php

namespace App\BooksBundle\Service\Editor;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Exception\EditorConflictException;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorFilesNotWellFormedException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Model\Epub\EpubArchive;
use App\BooksBundle\Model\Epub\EpubEncryption;
use App\BooksBundle\Model\Epub\EpubLinks;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubText;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Model\Epub\EpubXmlFile;
use App\BooksBundle\Model\Epub\XhtmlPageStructure;
use App\BooksBundle\Model\Epub\XhtmlTokenizer;

/**
 * Split an XHTML page at the cursor and merge pages, like Sigil's Split at Cursor and Merge (README §6.18).
 *
 * - **Split**: the text before the cursor stays in the page, which keeps its name and its place in the spine; the
 *   rest goes into a new page right after it (manifest and spine), "<name>_<n>.xhtml" in the same folder. The cut is
 *   made at the cursor in the bytes: the elements open there are closed at the end of the first part and opened again
 *   at the start of the second (their start tags copied without their id, so no id is there twice). The new page gets
 *   the same bytes before <body> (XML declaration, DOCTYPE, <html>, the whole <head>). The links whose fragment names
 *   an id that moved follow it into the new page, in every file (the nav, the NCX and the guide too), and the links
 *   to a place of the page itself ("#note") follow their id to the other part.
 * - **Merge**: the pages, in spine order, go into the first one: the content of each other body is appended before its
 *   </body>, and their <head>s are dropped (the preview warns of what is lost). Each part gets an id on the first
 *   element of its body (the one it has, else "section-N"): a link to a merged page becomes a link to that part of the
 *   first one, a link with a fragment keeps its fragment there, in every file (the nav's table of contents and
 *   landmarks, the NCX and the guide too). The merged pages then leave the manifest and the spine as a delete removes
 *   them (BookFileOperations::removeEntries()). An id in more than one page refuses the merge: its links would become
 *   ambiguous. So does a named entity (&nbsp;) the first page's DOCTYPE does not allow; a namespace prefix the parts
 *   use is declared on the first page's <html>.
 *
 * Both are changes made on the server (BookEditor::change()), each with a preview that writes nothing. Pages and
 * references are changed as text (EpubReferences: only the bytes of each href change), so the pages must be UTF-8 and
 * well-formed, and so must every XML file whose links change or that names the pages (README §6.10, well-formed
 * first). The package document is changed with DOM (EpubXmlFile), loaded before anything is written: everything is
 * checked before anything is written, and it is written last.
 */
class BookSplitMerge
{
    use PackageDocumentEditing;

    /** The manifest properties that tell what a page holds, with the element that needs each one */
    private const array CONTENT_PROPERTIES = ['mathml' => 'math', 'scripted' => 'script', 'svg' => 'svg', 'switch' => 'switch'];

    /** The properties a merged page passes on to the page it goes into */
    private const array MERGED_PROPERTIES = ['mathml', 'scripted', 'svg', 'switch', 'remote-resources'];

    /** Line breaks and the other white space XML knows */
    private const string WHITE_SPACE = " \t\r\n";

    public function __construct(
        private readonly BookEditor         $editor,
        private readonly BookFileOperations $operations,
        private readonly EpubReferences     $references,
        private readonly EpubWorkspace      $workspace,
    ) {
    }

    /**
     * What a split at the cursor would do, nothing written: the page and its ETag (to send back with the split), the
     * name of the new page, where the cut is (moved out of any markup the cursor was in), the elements closed and
     * opened again, how many anchors move, the files whose references change, the files that are not well-formed (the
     * split is refused while there are any) and those not read.
     *
     * @param int $line   from 1
     * @param int $column from 1, in UTF-16 units of the line as the editor shows it
     *
     * @return array{path: string, etag: string, new_path: string, line: int, column: int, reopened: list<string>, moved_ids: int, files: list<array{path: string, references: int}>, not_well_formed: list<array{path: string, line: ?int, message: string}>, skipped: list<array{path: string, reason: string}>}
     *
     * @throws EditorFilesNotWellFormedException when the page itself is not UTF-8 or not well-formed
     * @throws EditorException|EditorNotFoundException a page that cannot be split, a cursor where it cannot be cut
     */
    public function splitPreview(Book $book, string $path, int $line, int $column): array
    {
        return $this->editor->inspect($book, function (EpubWorkingCopy $copy, ?EpubPackage $package) use ($path, $line, $column): array {
            $split = $this->planSplit($copy, self::requirePackage($package), $path, $line, $column, null);
            [$cutLine, $cutColumn] = self::position($split['bytes'], $split['structure']->cut);

            return [
                'path' => $split['name'],
                'etag' => sha1($split['bytes']),
                'new_path' => $split['new_name'],
                'line' => $cutLine,
                'column' => $cutColumn,
                'reopened' => array_column($split['structure']->open, 'name'),
                'moved_ids' => count($split['moved']),
                'files' => $split['files'],
                'not_well_formed' => $split['plan']['not_well_formed'],
                'skipped' => $split['skipped'],
            ];
        });
    }

    /**
     * Splits the page at the cursor, when its sha1 is still $etag (the preview's; EditorConflictException otherwise).
     *
     * @return array{result: array{path: string, new_path: string, files: list<array{path: string, references: int}>}, changed: list<array{path: string, etag: string}>, added: list<string>, renamed: list<array{from: string, to: string}>, deleted: list<string>, state: array}
     */
    public function split(Book $book, string $path, string $etag, int $line, int $column): array
    {
        return $this->editor->change($book, 'split', function (EpubWorkingCopy $copy, ?EpubPackage $package) use ($path, $etag, $line, $column): array {
            $package = self::requirePackage($package);
            $split = $this->planSplit($copy, $package, $path, $line, $column, $etag);
            if ($split['plan']['not_well_formed'] !== []) {
                throw new EditorFilesNotWellFormedException($split['plan']['not_well_formed']);
            }
            $name = $split['name'];
            $newName = $split['new_name'];
            $this->checkLimits($copy, strlen($split['part2']));

            // Everything was checked and the package document changed in memory (planSplit()). The new page first:
            // if it cannot be added, nothing else was written
            $copy->add($newName, $split['part2']);
            $copy->write($name, $split['part1']);
            foreach ($split['plan']['edits'] as $file => $edits) {
                if ($file !== $name && $file !== $newName) {
                    $copy->write($file, EpubReferences::apply((string) $copy->read($file), $edits));
                }
            }
            $split['opf']->save($copy);

            return ['path' => $name, 'new_path' => $newName, 'files' => $split['files']];
        });
    }

    /**
     * What merging pages would do, nothing written: the pages in spine order (the first one receives the others) with
     * their ETags and the id of each part (added or already there), what each merged page loses (its <head>, the
     * attributes of its <body>: warnings), the ids found in more than one page (they refuse the merge), the files
     * whose references change, the files that are not well-formed (they refuse it too) and those not read.
     *
     * @param list<string> $paths
     *
     * @return array{path: string, pages: list<array{path: string, etag: string, part_id: ?string, id_added: bool}>, warnings: list<array{path: string, message: string}>, duplicate_ids: list<array{id: string, path: string, line: int}>, files: list<array{path: string, references: int}>, not_well_formed: list<array{path: string, line: ?int, message: string}>, skipped: list<array{path: string, reason: string}>}
     *
     * @throws EditorFilesNotWellFormedException when pages to merge are not UTF-8 or not well-formed
     * @throws EditorException|EditorNotFoundException pages that cannot be merged
     */
    public function mergePreview(Book $book, array $paths): array
    {
        return $this->editor->inspect($book, function (EpubWorkingCopy $copy, ?EpubPackage $package) use ($paths): array {
            $merge = $this->planMerge($copy, self::requirePackage($package), $paths, null);

            return [
                'path' => $merge['sink'],
                'pages' => $merge['pages'],
                'warnings' => $merge['warnings'],
                'notes' => $merge['notes'],
                'duplicate_ids' => $merge['duplicates'],
                'files' => $merge['files'],
                'not_well_formed' => $merge['plan']['not_well_formed'],
                'skipped' => $merge['skipped'],
            ];
        });
    }

    /**
     * Merges the pages into the first of them in spine order, when each one's sha1 is still the ETag of the preview
     * (EditorConflictException otherwise).
     *
     * @param list<array{path: string, etag: string}> $files
     *
     * @return array{result: array{path: string, merged: list<string>, files: list<array{path: string, references: int}>, warnings: list<string>}, changed: list<array{path: string, etag: string}>, added: list<string>, renamed: list<array{from: string, to: string}>, deleted: list<string>, state: array}
     */
    public function merge(Book $book, array $files): array
    {
        return $this->editor->change($book, 'merge', function (EpubWorkingCopy $copy, ?EpubPackage $package) use ($files): array {
            $package = self::requirePackage($package);
            $etags = [];
            foreach ($files as ['path' => $path, 'etag' => $etag]) {
                $etags[$copy->resolve($path) ?? throw new EditorNotFoundException(sprintf('The book has no file "%s".', $path))] = $etag;
            }
            $merge = $this->planMerge($copy, $package, array_column($files, 'path'), $etags);
            if ($merge['plan']['not_well_formed'] !== []) {
                throw new EditorFilesNotWellFormedException($merge['plan']['not_well_formed']);
            }
            if ($merge['duplicates'] !== []) {
                $ids = array_values(array_unique(array_column($merge['duplicates'], 'id')));
                throw new EditorException(sprintf(
                    '%d id(s) are in more than one of the pages: their links would become ambiguous (%s). Rename them first.',
                    count($ids),
                    implode(', ', array_slice($ids, 0, 5)) . (count($ids) > 5 ? '…' : ''),
                ));
            }
            $sink = $merge['sink'];
            $merged = array_keys($merge['merged']);

            $copy->write($sink, $merge['result']);
            foreach ($merge['plan']['edits'] as $file => $edits) {
                if ($file !== $sink && !isset($merge['merged'][$file])) {
                    $copy->write($file, EpubReferences::apply((string) $copy->read($file), $edits));
                }
            }
            // The package document was loaded and changed (guide, properties) before anything was written: the removal
            // changes it further and writes it once
            $removed = $this->operations->removeEntries($copy, $package, $merged, $merge['opf']);
            $warnings = $removed['warnings'];
            if ($merge['landmarks']) {
                array_push($warnings, ...$this->dropRepeatedLandmarks($copy, $package, $sink));
            }

            return ['path' => $sink, 'merged' => $merged, 'files' => $merge['files'], 'warnings' => $warnings];
        });
    }

    /**
     * The byte offset of a position of the editor in a file: the line from 1 (a line break is "\r\n", "\r" or "\n",
     * as EpubText reads them), the column from 1 in UTF-16 units of the line (a character outside the BMP counts 2),
     * after the byte order mark. A column in the middle of such a character is its start.
     *
     * @throws EditorException when the line or the column is past the end of the file or of the line
     */
    public static function byteOffset(string $bytes, int $line, int $column): int
    {
        $length = strlen($bytes);
        $position = str_starts_with($bytes, "\u{FEFF}") ? 3 : 0;
        for ($current = 1; $current < $line; ++$current) {
            $break = $position + strcspn($bytes, "\r\n", $position);
            if ($break >= $length) {
                throw new EditorException(sprintf('The page has no line %d: it changed since the cursor was put there.', $line));
            }
            $position = $break + (substr($bytes, $break, 2) === "\r\n" ? 2 : 1);
        }
        $end = $position + strcspn($bytes, "\r\n", $position);
        $units = $column - 1;
        while ($units > 0) {
            if ($position >= $end) {
                throw new EditorException(sprintf('Line %d of the page has no column %d: it changed since the cursor was put there.', $line, $column));
            }
            $byte = ord($bytes[$position]);
            $size = $byte < 0x80 ? 1 : ($byte < 0xE0 ? 2 : ($byte < 0xF0 ? 3 : 4));
            $width = $size === 4 ? 2 : 1;
            if ($width > $units) {
                break;
            }
            $units -= $width;
            $position += $size;
        }

        return $position;
    }

    /**
     * The editor's line and column (from 1, the column in UTF-16 units) of a byte offset: the inverse of byteOffset().
     *
     * @return array{int, int}
     */
    public static function position(string $bytes, int $offset): array
    {
        $start = str_starts_with($bytes, "\u{FEFF}") ? 3 : 0;
        $before = substr($bytes, $start, max(0, $offset - $start));
        $lines = preg_split('/\r\n|\r|\n/', $before) ?: [''];
        $last = (string) end($lines);

        return [count($lines), intdiv(strlen((string) mb_convert_encoding($last, 'UTF-16LE', 'UTF-8')), 2) + 1];
    }

    /**
     * The split, planned in memory: the two parts, the new name, the anchors that move, the reference edits of the
     * other files.
     *
     * The package document is loaded and changed here, in memory (splitPackage()): split() writes it last, but nothing
     * is written before it loaded.
     *
     * @return array{name: string, new_name: string, bytes: string, structure: XhtmlPageStructure, part1: string, part2: string, moved: array<string, true>, plan: array{edits: array<string, list<array{int, int, string}>>, files: list<array{path: string, references: int}>, not_well_formed: list<array{path: string, line: ?int, message: string}>}, files: list<array{path: string, references: int}>, opf: EpubXmlFile, skipped: list<array{path: string, reason: string}>}
     */
    private function planSplit(EpubWorkingCopy $copy, EpubPackage $package, string $path, int $line, int $column, ?string $etag): array
    {
        $name = $copy->resolve($path) ?? throw new EditorNotFoundException(sprintf('The book has no file "%s".', $path));
        $this->checkPage($copy, $package, $name, 'split');
        $bytes = $copy->read($name) ?? throw new EditorNotFoundException(sprintf('The book has no file "%s".', $name));
        if ($etag !== null && sha1($bytes) !== $etag) {
            throw new EditorConflictException(EditorConflictException::REASON_ETAG, sprintf('"%s" changed since the split was previewed.', $name));
        }
        $this->requireWellFormed([$name => $bytes]);

        $structure = XhtmlPageStructure::read($bytes, self::byteOffset($bytes, $line, $column));
        if (!$structure->cutInBody) {
            throw new EditorException('Put the cursor in the body of the page, where it should be cut.');
        }
        if (!$structure->contentBefore) {
            throw new EditorException('Nothing is before the cursor: the first part would be empty.');
        }
        if (!$structure->contentAfter) {
            throw new EditorException('Nothing is after the cursor: the second part would be empty.');
        }
        $newName = $this->newName($copy, $name);
        [$part1, $part2] = self::cut($structure);

        // The anchors of each part: an element belongs to the part where its start tag is. Those of the elements
        // open at the cut stay in the first part (their copies in the second one have no id)
        $kept = [];
        $moved = [];
        foreach ($structure->anchors as ['id' => $id, 'offset' => $offset]) {
            if ($offset < $structure->cut) {
                $kept[$id] = true;
            } else {
                $moved[$id] = true;
            }
        }

        // The package document is changed with DOM (splitPackage()): its guide is retargeted there
        $scan = $this->references->scan($copy, $package, [$name => true, $package->opfPath => true]);
        $scan['files'][$name] = EpubReferences::scanBytes($copy, $name, $part1, true);
        $scan['files'][$newName] = EpubReferences::scanBytes($copy, $newName, $part2, true);
        $retarget = static function (string $file, array $reference) use ($name, $newName, $kept, $moved): ?array {
            $id = self::fragmentOf($reference['suffix']);
            if ($id === null || $reference['target'] === null) {
                return null;
            }
            if ($reference['same_document'] ?? false) {
                // "#id" in the first part to an id that moved, in the second part to an id that stayed
                if ($file === $name && isset($moved[$id]) && !isset($kept[$id])) {
                    return [$newName, $reference['suffix']];
                }
                if ($file === $newName && isset($kept[$id]) && !isset($moved[$id])) {
                    return [$name, $reference['suffix']];
                }

                return null;
            }

            return $reference['target'] === $name && isset($moved[$id]) && !isset($kept[$id]) ? [$newName, $reference['suffix']] : null;
        };
        $plan = $this->references->plan($scan, [], $retarget, [$name]);
        $part1 = EpubReferences::apply($part1, $plan['edits'][$name] ?? []);
        $part2 = EpubReferences::apply($part2, $plan['edits'][$newName] ?? []);
        // Made from a well-formed page, both parts are well-formed: a part that is not would be a fault of the cut
        foreach ([$name => $part1, $newName => $part2] as $part => $partBytes) {
            $problem = $this->references->wellFormednessProblem($part, $partBytes);
            if ($problem !== null) {
                throw new EditorException(sprintf('The page cannot be split there: "%s" would not be well-formed (%s).', $part, $problem['message']));
            }
        }
        [$opf, $guide] = $this->splitPackage($copy, $package, $name, $newName, $structure, $retarget);
        // The two parts are written whole: they are not files whose references are updated
        $files = array_values(array_filter($plan['files'], static fn (array $file): bool => $file['path'] !== $name && $file['path'] !== $newName));
        if ($guide > 0) {
            $files[] = ['path' => $package->opfPath, 'references' => $guide];
        }

        return [
            'name' => $name,
            'new_name' => $newName,
            'bytes' => $bytes,
            'structure' => $structure,
            'part1' => $part1,
            'part2' => $part2,
            'moved' => $moved,
            'plan' => $plan,
            'files' => $files,
            'opf' => $opf,
            'skipped' => $scan['skipped'],
        ];
    }

    /**
     * The two parts of a page cut at the structure's cut. The first part is the page up to the cut, the elements open
     * there closed, then its </body> and what follows. The second part is the page up to its <body> start tag (byte
     * for byte), that start tag without its id, the elements open at the cut opened again (their start tags without
     * their id, nor the name of an <a>), the rest of the body, and the same end. Between elements of the body itself
     * (no element open at the cut) the white space at the cut is dropped, and each part gets a line break before
     * </body>, or after <body>.
     *
     * @return array{string, string}
     */
    private static function cut(XhtmlPageStructure $structure): array
    {
        $bytes = $structure->bytes;
        $cut = (int) $structure->cut;
        $lineBreak = str_contains($bytes, "\r\n") ? "\r\n" : "\n";
        $before = substr($bytes, 0, $cut);
        $after = substr($bytes, $cut, $structure->bodyEnd - $cut);
        $end = substr($bytes, $structure->bodyEnd);
        $closing = '';
        $opening = '';
        foreach ($structure->open as $element) {
            $closing = '</' . $element['name'] . '>' . $closing;
            $opening .= XhtmlTokenizer::withoutAttributes(substr($bytes, $element['offset'], $element['length']), XhtmlTokenizer::localName($element['name']) === 'a' ? ['id', 'name'] : ['id']);
        }
        if ($structure->open === []) {
            $before = rtrim($before, self::WHITE_SPACE);
            $after = ltrim($after, self::WHITE_SPACE);
        }

        return [
            $before . $closing . $lineBreak . $end,
            substr($bytes, 0, $structure->bodyStart) . XhtmlTokenizer::withoutAttributes($structure->bodyTag(), ['id']) . $lineBreak . $opening . $after . $end,
        ];
    }

    /**
     * The name of the second part: "<name>_<n>.<extension>" in the folder of the page, the first n from 1 that no
     * file has (in any letter case), checked as any new name (EpubWorkingCopy::checkNewName()).
     */
    private function newName(EpubWorkingCopy $copy, string $name): string
    {
        $folder = EpubPackage::dirname($name);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $stem = pathinfo($name, PATHINFO_FILENAME);
        for ($number = 1; ; ++$number) {
            $candidate = ($folder === '' ? '' : $folder . '/') . $stem . '_' . $number . ($extension === '' ? '' : '.' . $extension);
            if ($copy->resolve($candidate) === null) {
                // Any other reason not to use it (a name too long) is the reason not to split
                return $copy->checkNewName($candidate);
            }
        }
    }

    /**
     * The new page in the package document, changed in memory (split() writes it after the pages):
     * - its manifest item right after the page's (an id made from its file name, as new files get them), its itemref
     *   right after the page's, linear or not as the page;
     * - of the properties that tell what a page holds (mathml, scripted, svg, switch), each part keeps those of the
     *   page it still needs: an element of that kind in it, the new page counting the head it copies and the elements
     *   opened again. A property whose element the page does not have (scripted for a form or an onclick) gives no
     *   hint of where it is needed: both parts keep it. The new item also gets remote-resources when the page had it;
     * - the guide's references follow the ids that moved, as the references of the other files do.
     *
     * @param callable(string, array<string, mixed>): ?array{string, string} $retarget the split's
     *
     * @return array{EpubXmlFile, int} the package document, and how many guide references changed
     *
     * @throws EditorException when the package document cannot be loaded (nothing is written then)
     */
    private function splitPackage(EpubWorkingCopy $copy, EpubPackage $package, string $name, string $newName, XhtmlPageStructure $structure, callable $retarget): array
    {
        // The second part also has the elements open at the cut, opened again
        $reopened = array_map(static fn (array $element): string => XhtmlTokenizer::localName($element['name']), $structure->open);
        $item = $package->findItemByPath($name);
        $opf = EpubXmlFile::load($copy, $package->opfPath);
        $manifest = self::query($opf, '/*[local-name()="package"]/*[local-name()="manifest"]')[0]
            ?? throw new EditorException('The package document has no manifest.');
        $ids = [];
        $itemElement = null;
        foreach (self::query($opf, '//*[@id]') as $element) {
            $ids[$element->getAttribute('id')] = true;
            if ($item !== null && $element->localName === 'item' && $element->getAttribute('id') === $item['id']) {
                $itemElement = $element;
            }
        }
        $id = self::uniqueId($newName, $ids);

        $properties = [];
        $kept = [];
        foreach ($item['properties'] ?? [] as $property) {
            $element = self::CONTENT_PROPERTIES[$property] ?? null;
            if ($element !== null) {
                $anywhere = $structure->hasElement($element);
                $inNewPage = $structure->hasElement($element, (int) $structure->cut)
                    || $structure->hasElement($element, 0, $structure->bodyStart)
                    || in_array($element, $reopened, true);
                if (!$anywhere || $inNewPage) {
                    $properties[] = $property;
                }
                if ($anywhere && !$structure->hasElement($element, 0, $structure->cut)) {
                    continue;
                }
            } elseif ($property === 'remote-resources') {
                $properties[] = $property;
            }
            $kept[] = $property;
        }
        if ($itemElement !== null && $kept !== ($item['properties'] ?? [])) {
            $kept === [] ? $itemElement->removeAttribute('properties') : $itemElement->setAttribute('properties', implode(' ', $kept));
        }

        $attributes = ['id' => $id, 'href' => EpubPackage::relativeHref($package->getOpfDir(), $newName), 'media-type' => 'application/xhtml+xml'];
        if ($properties !== []) {
            $attributes['properties'] = implode(' ', $properties);
        }
        self::insertElement($manifest, self::newElement($manifest, 'item', $attributes), $itemElement);

        $spine = self::query($opf, '/*[local-name()="package"]/*[local-name()="spine"]')[0] ?? null;
        foreach ($spine !== null && $item !== null ? self::query($opf, '*[local-name()="itemref"]', $spine) : [] as $itemref) {
            if (trim($itemref->getAttribute('idref')) === $item['id']) {
                $new = self::newElement($spine, 'itemref', ['idref' => $id]);
                if (strtolower(trim($itemref->getAttribute('linear'))) === 'no') {
                    $new->setAttribute('linear', 'no');
                }
                self::insertElement($spine, $new, $itemref);
                break;
            }
        }

        return [$opf, $this->retargetGuide($copy, $package, $opf, $retarget, false)];
    }

    /**
     * The guide's references sent where $retarget says, in the package document loaded with DOM (it is changed with
     * DOM anyway, and must be loaded before anything is written). With $dropRepeated (a merge), a reference that now
     * says what another one says (the same type, the same target and fragment) is removed.
     *
     * @param callable(string, array<string, mixed>): ?array{string, string} $retarget
     *
     * @return int how many references changed
     */
    private function retargetGuide(EpubWorkingCopy $copy, EpubPackage $package, EpubXmlFile $opf, callable $retarget, bool $dropRepeated): int
    {
        $opfDir = $package->getOpfDir();
        $changed = 0;
        $kept = [];
        $retargeted = [];
        foreach (self::query($opf, '/*[local-name()="package"]/*[local-name()="guide"]/*[local-name()="reference"]') as $reference) {
            [$path, $suffix] = EpubLinks::target($opfDir, $reference->getAttribute('href'));
            $target = $path === '' ? null : ($copy->resolve($path) ?? $path);
            $new = $path === '' ? null : $retarget($package->opfPath, ['target' => $copy->resolve($path), 'suffix' => $suffix, 'same_document' => false, 'offset' => -1]);
            if ($new !== null) {
                $reference->setAttribute('href', EpubPackage::relativeHref($opfDir, $new[0]) . $new[1]);
                [$target, $suffix] = $new;
                ++$changed;
            }
            $key = strtolower(trim($reference->getAttribute('type'))) . "\0" . $target . $suffix;
            if ($new === null) {
                $kept[$key] = true;
            } else {
                $retargeted[] = [$reference, $key];
            }
        }
        foreach ($dropRepeated ? $retargeted : [] as [$reference, $key]) {
            if (isset($kept[$key])) {
                self::removeElement($reference);
            }
            $kept[$key] = true;
        }

        return $changed;
    }

    /**
     * The merge, planned in memory: the pages in spine order, the id of each part, the warnings, the ids in more than
     * one page, the reference edits, and the first page as it will be written.
     *
     * @param list<string>               $paths
     * @param array<string, string>|null $etags entry name => the sha1 it must still have
     *
     * @return array{sink: string, pages: list<array{path: string, etag: string, part_id: ?string, id_added: bool}>, merged: array<string, array{part_id: string, body_id: ?string, add_id: bool}>, warnings: list<array{path: string, message: string}>, duplicates: list<array{id: string, path: string, line: int}>, plan: array{edits: array<string, list<array{int, int, string}>>, files: list<array{path: string, references: int}>, not_well_formed: list<array{path: string, line: ?int, message: string}>}, files: list<array{path: string, references: int}>, skipped: list<array{path: string, reason: string}>, result: string}
     */
    private function planMerge(EpubWorkingCopy $copy, EpubPackage $package, array $paths, ?array $etags): array
    {
        $names = [];
        foreach ($paths as $path) {
            $name = $copy->resolve($path) ?? throw new EditorNotFoundException(sprintf('The book has no file "%s".', $path));
            if (isset($names[$name])) {
                throw new EditorException(sprintf('"%s" is given twice.', $name));
            }
            $this->checkPage($copy, $package, $name, 'merged');
            $names[$name] = true;
        }
        if (count($names) < 2) {
            throw new EditorException('Choose at least two pages to merge.');
        }
        // In spine order: the first one receives the others
        $order = [];
        foreach ($package->spine as $index => ['idref' => $idref]) {
            $page = isset($package->manifest[$idref]) ? $copy->resolve($package->manifest[$idref]['path']) : null;
            if ($page !== null && isset($names[$page]) && !isset($order[$page])) {
                $order[$page] = $index;
            }
        }
        foreach (array_keys($names) as $name) {
            if (!isset($order[$name])) {
                throw new EditorException(sprintf('"%s" is not in the spine: only pages of the spine are merged, in its order.', $name));
            }
        }
        asort($order);
        $pages = [];
        foreach (array_keys($order) as $name) {
            $pages[$name] = $copy->read($name) ?? throw new EditorNotFoundException(sprintf('The book has no file "%s".', $name));
        }
        if ($etags !== null) {
            $changed = array_keys(array_filter($pages, static fn (string $bytes, string $name): bool => sha1($bytes) !== ($etags[$name] ?? null), ARRAY_FILTER_USE_BOTH));
            if ($changed !== []) {
                throw new EditorConflictException(EditorConflictException::REASON_ETAG, sprintf('Changed since the merge was previewed: %s.', implode(', ', $changed)));
            }
        }
        $this->requireWellFormed($pages);
        $structures = array_map(static fn (string $bytes): XhtmlPageStructure => XhtmlPageStructure::read($bytes), $pages);
        $sink = (string) array_key_first($pages);
        if ($structures[$sink]->isBodyEmptyElement()) {
            throw new EditorException(sprintf('The body of "%s" is an empty-element tag (<body/>): write it as <body></body> first.', $sink));
        }

        // Every id of every page, and those of the body's content found in more than one page
        $taken = [];
        $where = [];
        foreach ($structures as $name => $structure) {
            foreach ($structure->anchors as ['id' => $id]) {
                $taken[$id] = true;
            }
            $anchors = $structure->contentAnchors();
            // The body of the first page stays, with its id; the other bodies go
            $bodyId = $structure->bodyId();
            if ($name === $sink && $bodyId !== null) {
                $anchors = [$bodyId => $structure->bodyStart] + $anchors;
            }
            foreach ($anchors as $id => $offset) {
                $where[$id][] = ['id' => (string) $id, 'path' => $name, 'line' => $structure->lineOf($offset)];
            }
        }
        $duplicates = [];
        foreach ($where as $occurrences) {
            if (count($occurrences) > 1) {
                array_push($duplicates, ...$occurrences);
            }
        }

        // The id of each part: the one its first element has, else a new one
        $merged = [];
        $list = [['path' => $sink, 'etag' => sha1($pages[$sink]), 'part_id' => null, 'id_added' => false]];
        $number = 0;
        foreach (array_slice(array_keys($pages), 1) as $name) {
            $first = $structures[$name]->firstChild
                ?? throw new EditorException(sprintf('The body of "%s" has no element that a link could point to: put its text in an element (a <p>, a <div>) first.', $name));
            $partId = $first['id'];
            if ($partId === null) {
                do {
                    $partId = 'section-' . ++$number;
                } while (isset($taken[$partId]));
                $taken[$partId] = true;
            }
            $merged[$name] = ['part_id' => $partId, 'body_id' => $structures[$name]->bodyId(), 'add_id' => $first['id'] === null];
            $list[] = ['path' => $name, 'etag' => sha1($pages[$name]), 'part_id' => $partId, 'id_added' => $first['id'] === null];
        }

        // The references: to a merged page, the same place of the first page (its part when the link has no
        // fragment), in every file: the nav's table of contents and landmarks, the NCX, the guide too. The package
        // document is changed with DOM (its guide here, its manifest and spine by the removal), encryption.xml by the
        // removal
        $except = [$package->opfPath => true];
        $encryptionPath = $copy->resolve(EpubEncryption::PATH);
        if ($encryptionPath !== null) {
            $except[$encryptionPath] = true;
        }
        $scan = $this->references->scan($copy, $package, $except);
        // The links of a merged page to a place of itself: the one to its <body>, which goes, must go to its part
        foreach (array_keys($merged) as $name) {
            $scan['files'][$name] = EpubReferences::scanBytes($copy, $name, $pages[$name], true);
        }
        $navPath = EpubReferences::navPath($copy, $package);
        $landmarks = $navPath !== null && isset($scan['files'][$navPath]) ? EpubReferences::landmarksRanges($scan['files'][$navPath]['bytes']) : [];
        $landmarksRetargeted = false;
        $retarget = static function (string $file, array $reference) use ($sink, $merged, $navPath, $landmarks, &$landmarksRetargeted): ?array {
            $target = $reference['target'];
            if ($target === null || !isset($merged[$target])) {
                return null;
            }
            $id = self::fragmentOf($reference['suffix']);
            if ($reference['same_document'] ?? false) {
                return $id === $merged[$target]['body_id'] ? [$sink, '#' . str_replace('%', '%25', $merged[$target]['part_id'])] : null;
            }
            if ($file === $navPath) {
                foreach ($landmarks as [$start, $end]) {
                    if ($reference['offset'] >= $start && $reference['offset'] < $end) {
                        $landmarksRetargeted = true;
                    }
                }
            }
            if ($id === null || $id === '' || $id === $merged[$target]['body_id']) {
                // The page, or its <body>, which goes: the first element of its part
                $hash = strpos($reference['suffix'], '#');
                $query = $hash === false ? $reference['suffix'] : substr($reference['suffix'], 0, $hash);

                return [$sink, $query . '#' . str_replace('%', '%25', $merged[$target]['part_id'])];
            }

            return [$sink, $reference['suffix']];
        };
        $moves = array_fill_keys(array_keys($merged), $sink);
        $plan = $this->references->plan($scan, $moves, $retarget, array_keys($merged));

        $warnings = [];
        foreach (array_keys($merged) as $name) {
            foreach (self::headDifferences($copy, $sink, $structures[$sink], $name, $structures[$name]) as $message) {
                $warnings[] = ['path' => $name, 'message' => $message];
            }
        }
        $this->checkEntities($pages, $structures);
        [$declarations, $notes] = self::missingPrefixes($pages, $structures);

        // The package document, loaded before anything is written: the guide follows as the other references do (a
        // reference that then repeats another one goes), the first page's item gets the properties of the others
        $opf = EpubXmlFile::load($copy, $package->opfPath);
        $guide = $this->retargetGuide($copy, $package, $opf, $retarget, true);
        self::passOnProperties($opf, $package, $sink, array_keys($merged));

        $result = self::join($pages, $plan['edits'], $merged, $declarations);
        if (strlen($result) > EpubArchive::MAX_TEXT_BYTES) {
            throw new EditorException(sprintf('The merged page would be larger than the %d MB the editor opens.', EpubArchive::MAX_TEXT_BYTES / 1024 / 1024));
        }
        $problem = $this->references->wellFormednessProblem($sink, $result);
        if ($problem !== null) {
            throw new EditorException(sprintf('The pages cannot be merged: "%s" would not be well-formed (%s).', $sink, $problem['message']));
        }

        return [
            'sink' => $sink,
            'pages' => $list,
            'merged' => $merged,
            'warnings' => $warnings,
            'notes' => $notes,
            'duplicates' => $duplicates,
            'plan' => $plan,
            // The pages themselves are not listed: the first one is written whole, the others go
            'files' => [
                ...array_values(array_filter($plan['files'], static fn (array $file): bool => $file['path'] !== $sink && !isset($merged[$file['path']]))),
                ...($guide > 0 ? [['path' => $package->opfPath, 'references' => $guide]] : []),
            ],
            'skipped' => $scan['skipped'],
            'opf' => $opf,
            'landmarks' => $landmarksRetargeted,
            'result' => $result,
        ];
    }

    /**
     * The first page with the content of the others' bodies before its </body>, each part's references already
     * changed and its id added on its first element. The white space at the end of the first body and around each
     * part is dropped, each part starts on a line of its own, and the parts take the line breaks of the first page.
     *
     * The namespace prefixes the parts use but the first page does not declare are declared on its <html>.
     *
     * @param array<string, string>                           $pages        entry name => bytes, in spine order
     * @param array<string, list<array{int, int, string}>>    $edits
     * @param array<string, array{part_id: string, add_id: bool}> $merged       in spine order
     * @param array<string, string>                           $declarations prefix => namespace, to declare on <html>
     */
    private static function join(array $pages, array $edits, array $merged, array $declarations): string
    {
        $sink = (string) array_key_first($pages);
        $bytes = EpubReferences::apply($pages[$sink], $edits[$sink] ?? []);
        $lineBreak = str_contains($bytes, "\r\n") ? "\r\n" : "\n";
        $structure = XhtmlPageStructure::read($bytes);
        $joined = rtrim(substr($bytes, 0, $structure->bodyEnd), self::WHITE_SPACE);
        foreach ($merged as $name => ['part_id' => $partId, 'add_id' => $addId]) {
            $part = EpubReferences::apply($pages[$name], $edits[$name] ?? []);
            $partStructure = XhtmlPageStructure::read($part);
            $first = $partStructure->firstChild ?? throw new EditorException(sprintf('The body of "%s" has no element.', $name));
            $attribute = $addId ? ' id="' . htmlspecialchars($partId, ENT_XML1 | ENT_QUOTES, 'UTF-8') . '"' : '';
            // Right after the name of the element
            $part = substr_replace($part, $attribute, $first['offset'] + 1 + strlen($first['name']), 0);
            $length = $partStructure->bodyEnd - $partStructure->contentStart() + strlen($attribute);
            $content = trim(substr($part, $partStructure->contentStart(), $length), self::WHITE_SPACE);
            $joined .= $lineBreak . preg_replace('/\r\n|\r|\n/', $lineBreak, $content);
        }
        if ($declarations !== [] && $structure->htmlStart !== null) {
            $attributes = '';
            foreach ($declarations as $prefix => $namespace) {
                $attributes .= sprintf(' xmlns:%s="%s"', $prefix, htmlspecialchars($namespace, ENT_XML1 | ENT_QUOTES, 'UTF-8'));
            }
            // Before the ">" of the <html> start tag, after its last attribute
            $joined = substr_replace($joined, $attributes, $structure->htmlStart + strlen((string) $structure->htmlTag) - 1, 0);
        }

        return $joined . $lineBreak . substr($bytes, $structure->bodyEnd);
    }

    /**
     * What a merged page loses that the first page does not have: its style sheets, <style> blocks and scripts (its
     * <head> is dropped), the attributes of its <body> (but its id), the language and direction of its <html>.
     *
     * @return list<string>
     */
    private static function headDifferences(EpubWorkingCopy $copy, string $sink, XhtmlPageStructure $sinkStructure, string $name, XhtmlPageStructure $structure): array
    {
        $styleSheets = static function (string $page, XhtmlPageStructure $structure) use ($copy): array {
            $sheets = [];
            foreach ($structure->headLinks as ['rel' => $rel, 'href' => $href]) {
                if (in_array('stylesheet', preg_split('/\s+/', strtolower($rel)) ?: [], true) && trim($href) !== '') {
                    $path = EpubPackage::resolveHref(EpubPackage::dirname($page), $href);
                    $sheets[] = $copy->resolve($path) ?? $path;
                }
            }

            return $sheets;
        };
        $differences = [];
        $own = $styleSheets($name, $structure);
        $sinkSheets = $styleSheets($sink, $sinkStructure);
        if (array_values(array_unique($own)) !== array_values(array_unique($sinkSheets))) {
            $differences[] = sprintf(
                'Its style sheets (%s) are not those of "%s" (%s), which will style its text.',
                $own === [] ? 'none' : implode(', ', array_map('basename', $own)),
                basename($sink),
                $sinkSheets === [] ? 'none' : implode(', ', array_map('basename', $sinkSheets)),
            );
        }
        $trimmed = static fn (array $blocks): array => array_map(static fn (string $block): string => trim($block), $blocks);
        if (array_diff($trimmed($structure->headStyles), $trimmed($sinkStructure->headStyles)) !== []) {
            $differences[] = sprintf('Its <style> block(s) are dropped with its <head>; "%s" does not have them.', basename($sink));
        }
        if (array_diff($trimmed($structure->headScripts), $trimmed($sinkStructure->headScripts)) !== []) {
            $differences[] = sprintf('Its scripts are dropped with its <head>; "%s" does not have them.', basename($sink));
        }

        $attributes = static function (string $tag, array $names = []): array {
            $found = [];
            foreach (XhtmlTokenizer::attributes($tag) as ['name' => $attribute, 'value' => $value]) {
                if ($names === [] ? $attribute !== 'id' && $attribute !== 'xmlns' && !str_starts_with($attribute, 'xmlns:') : in_array($attribute, $names, true)) {
                    $found[$attribute] = $value;
                }
            }
            ksort($found);

            return $found;
        };
        $describe = static fn (array $found): string => implode(' ', array_map(static fn (string $attribute, string $value): string => sprintf('%s="%s"', $attribute, $value), array_keys($found), $found));
        $body = $attributes($structure->bodyTag());
        $lost = array_diff_assoc($body, $attributes($sinkStructure->bodyTag()));
        if ($lost !== []) {
            $differences[] = sprintf('The attributes of its <body> are lost: %s.', $describe($lost));
        }
        $language = ['lang', 'xml:lang', 'dir'];
        $html = $attributes((string) $structure->htmlTag, $language);
        if ($html !== $attributes((string) $sinkStructure->htmlTag, $language)) {
            $differences[] = sprintf('Its language or direction (%s) is not the one of "%s".', $html === [] ? 'none' : $describe($html), basename($sink));
        }

        return $differences;
    }

    /**
     * The properties of the merged pages that tell what they hold (mathml, scripted, svg, switch, remote-resources)
     * go to the item of the page that holds them now, in the package document loaded with DOM.
     *
     * @param list<string> $merged
     */
    private static function passOnProperties(EpubXmlFile $opf, EpubPackage $package, string $sink, array $merged): void
    {
        $item = $package->findItemByPath($sink);
        if ($item === null) {
            return;
        }
        $properties = $item['properties'];
        foreach ($merged as $name) {
            foreach ($package->findItemByPath($name)['properties'] ?? [] as $property) {
                if (in_array($property, self::MERGED_PROPERTIES, true) && !in_array($property, $properties, true)) {
                    $properties[] = $property;
                }
            }
        }
        if ($properties === $item['properties']) {
            return;
        }
        foreach (self::query($opf, '/*[local-name()="package"]/*[local-name()="manifest"]/*[local-name()="item"]') as $element) {
            if ($element->getAttribute('id') === $item['id']) {
                $element->setAttribute('properties', implode(' ', $properties));
            }
        }
    }

    /**
     * After a merge sent landmarks of the nav to the first page: a landmark that now says what an earlier one says
     * (the same type, the same target and fragment) is removed with its item. A nav that cannot be loaded keeps them,
     * with a warning, as a delete leaves its landmarks.
     *
     * @return list<string> warnings
     */
    private function dropRepeatedLandmarks(EpubWorkingCopy $copy, EpubPackage $package, string $sink): array
    {
        $navPath = EpubReferences::navPath($copy, $package);
        if ($navPath === null) {
            return [];
        }
        try {
            $nav = EpubXmlFile::load($copy, $navPath);
        } catch (EditorException $e) {
            return [sprintf('The landmarks of "%s" were left as they are: %s', $navPath, $e->getMessage())];
        }
        $navDir = EpubPackage::dirname($navPath);
        $seen = [];
        $removed = false;
        foreach (self::query($nav, '//*[local-name()="nav"][contains(concat(" ", normalize-space(@*[local-name()="type"]), " "), " landmarks ")]//*[local-name()="a"]') as $link) {
            [$path, $suffix] = EpubLinks::target($navDir, $link->getAttribute('href'));
            $target = $path === '' ? '' : ($copy->resolve($path) ?? $path);
            $type = '';
            foreach ($link->attributes ?? [] as $attribute) {
                if ($attribute->localName === 'type') {
                    $type = (string) preg_replace('/\s+/', ' ', trim($attribute->value));
                }
            }
            $key = $type . "\0" . $target . $suffix;
            if (isset($seen[$key]) && $target === $sink) {
                $item = $link->parentNode;
                self::removeElement($item instanceof \DOMElement && $item->localName === 'li' ? $item : $link);
                $removed = true;
                continue;
            }
            $seen[$key] = true;
        }
        if ($removed) {
            $nav->save($copy);
        }

        return [];
    }

    /**
     * Refuses named entity references (&nbsp;) of the merged pages that the first page's DOCTYPE does not declare:
     * XML knows &amp; &lt; &gt; &quot; &apos;, and an XHTML DOCTYPE lets the browsers read XHTML's (README §6.9). A
     * part written into a page without that DOCTYPE would not be well-formed any more.
     *
     * @param array<string, string>             $pages      entry name => bytes, in spine order
     * @param array<string, XhtmlPageStructure> $structures
     *
     * @throws EditorException naming the entity and the page
     */
    private function checkEntities(array $pages, array $structures): void
    {
        $sink = (string) array_key_first($pages);
        $xhtmlDoctype = XmlWellFormednessChecker::hasXhtmlDoctype((string) EpubText::decode($pages[$sink])?->text);
        foreach (array_slice($structures, 1, null, true) as $name => $structure) {
            foreach ($structure->entities as $entity => $offset) {
                $reference = '&' . $entity . ';';
                if (in_array($entity, ['amp', 'lt', 'gt', 'quot', 'apos'], true)
                    || ($xhtmlDoctype && html_entity_decode($reference, ENT_QUOTES | ENT_XHTML, 'UTF-8') !== $reference)) {
                    continue;
                }
                throw new EditorException(sprintf(
                    '"%s" uses the entity %s (line %d), which "%s" cannot use: its DOCTYPE %s. Write the character itself instead (Find and replace), then merge.',
                    $name,
                    $reference,
                    $structure->lineOf($offset),
                    basename($sink),
                    $xhtmlDoctype ? 'does not declare it' : 'is not an XHTML one, so only &amp; &lt; &gt; &quot; &apos; are known',
                ));
            }
        }
    }

    /**
     * The namespace prefixes the merged pages declare on their <html> or <body> (which go) and use in their content,
     * but the first page does not declare there: each one to declare on the first page's <html>, with a note.
     * A prefix the first page binds to another namespace is refused.
     *
     * @param array<string, string>             $pages      entry name => bytes, in spine order
     * @param array<string, XhtmlPageStructure> $structures
     *
     * @return array{array<string, string>, list<array{path: string, message: string}>} prefix => namespace, and the notes
     *
     * @throws EditorException
     */
    private static function missingPrefixes(array $pages, array $structures): array
    {
        $sink = (string) array_key_first($pages);
        $declared = self::prefixDeclarations($structures[$sink]->bodyTag()) + self::prefixDeclarations((string) $structures[$sink]->htmlTag);
        $added = [];
        $notes = [];
        foreach (array_slice($structures, 1, null, true) as $name => $structure) {
            $content = substr($pages[$name], $structure->contentStart(), $structure->bodyEnd - $structure->contentStart());
            foreach (self::prefixDeclarations($structure->bodyTag()) + self::prefixDeclarations((string) $structure->htmlTag) as $prefix => $namespace) {
                if (!preg_match('/[<\s]' . preg_quote((string) $prefix, '/') . ':/', $content)) {
                    continue;
                }
                $bound = $declared[$prefix] ?? $added[$prefix] ?? null;
                if ($bound !== null && $bound !== $namespace) {
                    throw new EditorException(sprintf('"%s" binds the prefix "%s" to %s, "%s" to %s: one prefix cannot name two namespaces in one page.', $name, $prefix, $namespace, basename($sink), $bound));
                }
                if ($bound === null) {
                    $added[$prefix] = $namespace;
                    $notes[] = ['path' => (string) $name, 'message' => sprintf('Its prefix "%s" (%s) is declared on the <html> of "%s" too, for the elements and attributes that use it.', $prefix, $namespace, basename($sink))];
                }
            }
        }

        return [$added, $notes];
    }

    /**
     * The namespace prefixes a start tag declares: prefix => namespace.
     *
     * @return array<string, string>
     */
    private static function prefixDeclarations(string $tag): array
    {
        $declared = [];
        foreach (XhtmlTokenizer::attributes($tag) as ['name' => $name, 'value' => $value]) {
            if (str_starts_with($name, 'xmlns:')) {
                $declared[substr($name, 6)] = $value;
            }
        }

        return $declared;
    }

    /**
     * A page that may be split or merged: an XHTML page of the manifest, not the navigation document.
     */
    private function checkPage(EpubWorkingCopy $copy, EpubPackage $package, string $name, string $verb): void
    {
        $item = $package->findItemByPath($name);
        if ($item === null || $item['media_type'] !== 'application/xhtml+xml') {
            throw new EditorException(sprintf('"%s" is not an XHTML page of the manifest: only those are %s.', $name, $verb));
        }
        if ($name === EpubReferences::navPath($copy, $package)) {
            throw new EditorException(sprintf('"%s" is the navigation document: it cannot be %s.', $name, $verb));
        }
    }

    /**
     * Refuses pages that are not UTF-8 or not well-formed: they are cut and joined as text.
     *
     * @param array<string, string> $pages entry name => bytes
     *
     * @throws EditorFilesNotWellFormedException
     */
    private function requireWellFormed(array $pages): void
    {
        $problems = [];
        foreach ($pages as $name => $bytes) {
            $problem = $this->references->wellFormednessProblem((string) $name, $bytes);
            if ($problem !== null) {
                $problems[] = $problem;
            }
        }
        if ($problems !== []) {
            throw new EditorFilesNotWellFormedException($problems);
        }
    }

    /**
     * The limits of the extraction for one more file (EpubWorkspace): the number of files and the size of the book.
     */
    private function checkLimits(EpubWorkingCopy $copy, int $bytes): void
    {
        $entries = $copy->getEntries();
        if (count($entries) + 1 > $this->workspace->getMaxEntries()) {
            throw new EditorException(sprintf('A book in the editor has at most %d files.', $this->workspace->getMaxEntries()));
        }
        $total = $bytes;
        foreach ($entries as $entry) {
            $total += max(0, (int) @filesize($copy->getDir() . '/' . $entry['name']));
        }
        if ($total > $this->workspace->getMaxTotalBytes()) {
            throw new EditorException(sprintf('The book would be larger than %d MB once extracted.', $this->workspace->getMaxTotalBytes() / 1024 / 1024));
        }
    }

    /**
     * The id a "#fragment" names (percent-decoded), null without one. The suffix may have a "?query" first.
     */
    private static function fragmentOf(string $suffix): ?string
    {
        $hash = strpos($suffix, '#');

        return $hash === false ? null : rawurldecode(substr($suffix, $hash + 1));
    }

    /**
     * @throws EditorException when the package document does not parse: the manifest and spine could not be kept in step
     */
    private static function requirePackage(?EpubPackage $package): EpubPackage
    {
        return $package ?? throw new EditorException('The package document does not parse: fix it before splitting or merging pages.');
    }
}
