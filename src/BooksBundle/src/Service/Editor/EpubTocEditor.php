<?php

namespace App\BooksBundle\Service\Editor;

use App\BooksBundle\Exception\EditorConflictException;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Exception\EpubReadException;
use App\BooksBundle\Model\Api\EditorTocInput;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Model\Epub\EpubXhtmlPage;
use App\BooksBundle\Model\Epub\EpubXmlFile;
use App\BooksBundle\Model\Epub\EpubXmlNodes;

/**
 * The table of contents of a working copy (README §6.12), like Sigil's: read from the EPUB 3 navigation document (or
 * the NCX), generated from the headings of the pages, and written into the nav and the NCX, whichever the book has.
 *
 * A table of contents is a flat list of entries {title, path, fragment, depth}: depth 1 for the top level, each entry
 * at most one level deeper than the one before it. path is the entry name of the target file, fragment the id in it.
 *
 * - The nav is the manifest item with the "nav" property, its table of contents the <nav epub:type="toc">: only its
 *   list (its first <ol>, also inside a wrapper) is replaced; its heading, the other navs (landmarks, page-list) and
 *   the rest of the file stay. The list is written again from the entries: each title as plain text, no attributes.
 * - The NCX is the spine's "toc" item (else the manifest item of the NCX media type): its navMap's navPoints are
 *   written again (ids, playOrder from 1), its navInfo and navLabel, the pageList and the navLists stay, and the
 *   dtb:depth of its head says the new depth.
 * - The hrefs are relative to each file (EpubPackage::relativeHref()), with the fragment.
 * - Creating a nav or an NCX the book lacks needs the file operations (another tool): the answer says it.
 */
class EpubTocEditor
{
    /** The deepest level an entry may have */
    public const int MAX_DEPTH = 20;

    private const string NCX_MEDIA_TYPE = 'application/x-dtbncx+xml';
    private const array PAGE_MEDIA_TYPES = ['application/xhtml+xml', 'text/html'];
    private const array PAGE_EXTENSIONS = ['xhtml', 'html', 'htm'];

    /**
     * The table of contents of the book: {etag, source ("nav", "ncx" or null), nav: {path, error}|null,
     * ncx: {path, error}|null, entries: [{title, path, fragment, depth, missing}], warnings}.
     *
     * The entries come from the nav, else from the NCX (EPUB 2). An entry without a link in the book (a <span>, an
     * external URL) has a null path; missing is true for a path the book does not have. etag tells whether the nav or
     * the NCX changed before a write. The warnings also count the nav entries whose title has markup, which a write
     * makes plain text.
     */
    public function read(EpubWorkingCopy $copy, ?EpubPackage $package): array
    {
        $package = $this->requirePackage($package);
        $nav = $this->navName($copy, $package);
        $ncx = self::ncxName($copy, $package);
        $navInfo = $nav === null ? null : ['path' => $nav, 'error' => null];
        $ncxInfo = $ncx === null ? null : ['path' => $ncx, 'error' => null];

        $entries = null;
        $source = null;
        $marked = 0;
        if ($nav !== null) {
            try {
                $entries = $this->readNav($copy, EpubXmlFile::load($copy, $nav), $marked);
                $source = 'nav';
            } catch (EditorException $e) {
                $navInfo['error'] = $e->getMessage();
            }
        }
        if ($ncx !== null) {
            try {
                $fromNcx = $this->readNcx($copy, EpubXmlFile::load($copy, $ncx));
                if ($entries === null) {
                    $entries = $fromNcx;
                    $source = 'ncx';
                }
            } catch (EditorException $e) {
                $ncxInfo['error'] = $e->getMessage();
            }
        }
        $entries ??= [];

        $warnings = $this->missingFileWarnings($package, $nav, $ncx);
        $withoutTarget = count(array_filter($entries, static fn (array $entry): bool => $entry['path'] === null));
        if ($withoutTarget > 0) {
            $warnings[] = sprintf('%d entr%s no target in the book (a heading without a link, or a link outside the book): choose one before saving.', $withoutTarget, $withoutTarget === 1 ? 'y has' : 'ies have');
        }
        if ($marked > 0) {
            $warnings[] = sprintf('%d entr%s (ruby, a span, a line break...): writing the table of contents makes every title plain text.', $marked, $marked === 1 ? 'y has markup in its title' : 'ies have markup in their titles');
        }

        return [
            'etag' => $this->etag($copy, $nav, $ncx),
            'source' => $source,
            'nav' => $navInfo,
            'ncx' => $ncxInfo,
            'entries' => $entries,
            'warnings' => $warnings,
        ];
    }

    /**
     * The headings h1–h6 of the XHTML pages of the spine, in spine order, as a proposal (nothing is written):
     * {headings: [{path, index, level, title, id, new_id, line, excluded}], skipped: [{path, reason}]}.
     *
     * index: the position of the heading among the headings of its page; new_id: the id it would get (null when it has
     * one); excluded: the heading has Sigil's class "sigil_not_in_toc". The navigation document is left out (its
     * headings are the table of contents' own), and the pages that cannot be read (not well-formed...) are skipped.
     */
    public function generate(EpubWorkingCopy $copy, ?EpubPackage $package): array
    {
        $package = $this->requirePackage($package);
        $nav = $this->navName($copy, $package);
        $headings = [];
        $skipped = [];
        $seen = [];
        foreach ($package->spine as $itemref) {
            $item = $package->manifest[$itemref['idref']] ?? null;
            if ($item === null || !self::isPage($item)) {
                continue;
            }
            $name = $copy->resolve($item['path']);
            if ($name === null) {
                $skipped[] = ['path' => $item['path'], 'reason' => 'The file is missing.'];
                continue;
            }
            if ($name === $nav || isset($seen[$name])) {
                continue;
            }
            $seen[$name] = true;
            try {
                $page = EpubXhtmlPage::read($name, (string) $copy->read($name));
            } catch (EditorException|EpubReadException $e) {
                $skipped[] = ['path' => $name, 'reason' => $e->getMessage()];
                continue;
            }
            $proposed = $page->proposeIds();
            foreach ($page->headings as $index => $heading) {
                $headings[] = [
                    'path' => $name,
                    'index' => $index,
                    'level' => $heading['level'],
                    'title' => $heading['title'],
                    'id' => $heading['id'],
                    'new_id' => $proposed[$index] ?? null,
                    'line' => $heading['line'],
                    'excluded' => in_array('sigil_not_in_toc', $heading['classes'], true),
                ];
            }
        }

        return ['headings' => $headings, 'skipped' => $skipped];
    }

    /**
     * The elements of a file that have an id, to choose the target of an entry: {path, anchors: [{id, tag, text}],
     * truncated}.
     *
     * @throws EditorNotFoundException when the book has no such file
     */
    public function anchors(EpubWorkingCopy $copy, string $path): array
    {
        $name = $copy->resolve($path) ?? throw new EditorNotFoundException(sprintf('The book has no file "%s".', $path));
        try {
            $bytes = (string) $copy->read($name);
        } catch (EpubReadException $e) {
            throw new EditorException($e->getMessage(), 0, $e);
        }

        return ['path' => $name, ...EpubXhtmlPage::anchors($name, $bytes)];
    }

    /**
     * Writes a table of contents into the nav and the NCX of the book, and the ids its entries need into their pages
     * (an entry with heading_index points to a heading of its page that gets the entry's fragment as id; heading_text
     * is that heading's text when the proposal was made, to be sure it is still the same heading). Everything is
     * checked and built first, then written. Answers {toc (as read() answers it), ids_added: [{path, id}], warnings}.
     *
     * @throws EditorConflictException when the nav or the NCX changed since the table of contents was read (REASON_ETAG)
     * @throws EditorException         an entry that is not valid, a heading that changed, a nav or an NCX that cannot be
     *                                 changed, a book that has neither
     */
    public function write(EpubWorkingCopy $copy, ?EpubPackage $package, EditorTocInput $input): array
    {
        $package = $this->requirePackage($package);
        $nav = $this->navName($copy, $package);
        $ncx = self::ncxName($copy, $package);
        if ($nav === null && $ncx === null) {
            throw new EditorException('The book has neither a navigation document nor an NCX to write the table of contents into, and creating one is not possible here yet.');
        }
        if ($this->etag($copy, $nav, $ncx) !== $input->etag) {
            throw new EditorConflictException(EditorConflictException::REASON_ETAG, 'The navigation document or the NCX changed since the table of contents was read: read it again.');
        }
        $entries = $this->validEntries($copy, $input->entries);
        $position = 0;
        $tree = $this->tree($entries, $position);

        // The ids of the headings, page by page
        $pages = [];
        $added = [];
        foreach ($this->headingIds($entries) as $name => $ids) {
            if ($name === $nav) {
                throw new EditorException(sprintf('"%s" is the navigation document: its headings get no ids from here.', $name));
            }
            try {
                $bytes = (string) $copy->read($name);
            } catch (EpubReadException $e) {
                throw new EditorException($e->getMessage(), 0, $e);
            }
            $page = EpubXhtmlPage::read($name, $bytes);
            $wanted = [];
            foreach ($ids as $index => $heading) {
                $current = $page->headings[$index] ?? null;
                if ($current === null || ($heading['text'] !== null && $current['title'] !== $heading['text'])) {
                    throw new EditorException(sprintf('The headings of "%s" changed since the table of contents was generated: generate it again.', $name));
                }
                $wanted[$index] = $heading['id'];
                if ($current['id'] === null) {
                    $added[] = ['path' => $name, 'id' => $heading['id']];
                }
            }
            $changed = $page->withIds($wanted);
            if ($changed !== $bytes) {
                $pages[$name] = $changed;
            }
        }

        $navFile = $nav === null ? null : EpubXmlFile::load($copy, $nav);
        if ($navFile !== null) {
            $this->writeNav($navFile, $tree);
        }
        $ncxFile = $ncx === null ? null : EpubXmlFile::load($copy, $ncx);
        if ($ncxFile !== null) {
            $this->writeNcx($ncxFile, $tree, max(array_column($entries, 'depth')));
        }

        foreach ($pages as $name => $bytes) {
            $copy->write($name, $bytes);
        }
        $navFile?->save($copy);
        $ncxFile?->save($copy);

        $warnings = $this->missingFileWarnings($package, $nav, $ncx);
        $missing = count(array_filter($entries, static fn (array $entry): bool => $entry['missing']));
        if ($missing > 0) {
            $warnings[] = sprintf('%d entr%s to a file the book does not have.', $missing, $missing === 1 ? 'y points' : 'ies point');
        }

        return ['toc' => $this->read($copy, $package), 'ids_added' => $added, 'warnings' => $warnings];
    }

    // Reading

    private function requirePackage(?EpubPackage $package): EpubPackage
    {
        return $package ?? throw new EditorException('The package document does not parse: fix it in its tab first.');
    }

    private function navName(EpubWorkingCopy $copy, EpubPackage $package): ?string
    {
        foreach ($package->manifest as $item) {
            if (in_array('nav', $item['properties'], true)) {
                return $copy->resolve($item['path']);
            }
        }

        return null;
    }

    /**
     * The entry name of the NCX: the spine's "toc" item, else the manifest item of the NCX media type, never by file
     * name; null when the book has none (or not the file). The metadata editor finds it the same way for its dtb:uid.
     */
    public static function ncxName(EpubWorkingCopy $copy, EpubPackage $package): ?string
    {
        $item = $package->spineTocId !== null ? ($package->manifest[$package->spineTocId] ?? null) : null;
        if ($item === null) {
            foreach ($package->manifest as $candidate) {
                if ($candidate['media_type'] === self::NCX_MEDIA_TYPE) {
                    $item = $candidate;
                    break;
                }
            }
        }

        return $item === null ? null : $copy->resolve($item['path']);
    }

    private function etag(EpubWorkingCopy $copy, ?string $nav, ?string $ncx): string
    {
        return sha1(($nav === null ? '' : $copy->currentSha1($nav)) . '|' . ($ncx === null ? '' : $copy->currentSha1($ncx)));
    }

    /**
     * @return list<string>
     */
    private function missingFileWarnings(EpubPackage $package, ?string $nav, ?string $ncx): array
    {
        $warnings = [];
        if ($nav === null && $package->isEpub3()) {
            $warnings[] = 'The book has no navigation document (EPUB 3 reading systems need one): only the NCX is written. Creating a nav is not possible here yet.';
        }
        if ($ncx === null && $nav !== null) {
            $warnings[] = 'The book has no NCX: only the navigation document is written (EPUB 2 reading systems read the NCX).';
        }

        return $warnings;
    }

    private function tocNav(EpubXmlFile $file): ?\DOMElement
    {
        $nav = $file->xpath->query('//*[local-name()="nav"][contains(concat(" ", normalize-space(@epub:type), " "), " toc ")]')->item(0);

        return $nav instanceof \DOMElement ? $nav : null;
    }

    /**
     * The list of the toc nav: its first <ol>, also inside a wrapper (<nav><div><ol>), the one a write replaces.
     */
    private function tocList(EpubXmlFile $file, \DOMElement $toc): ?\DOMElement
    {
        $list = $file->xpath->query('.//*[local-name()="ol"]', $toc)->item(0);

        return $list instanceof \DOMElement ? $list : null;
    }

    /**
     * @param int $marked counts the entries whose label has markup (ruby, <span>, <br/>), which a write does not keep
     *
     * @return list<array{title: string, path: ?string, fragment: ?string, depth: int, missing: bool}>
     */
    private function readNav(EpubWorkingCopy $copy, EpubXmlFile $file, int &$marked): array
    {
        $toc = $this->tocNav($file) ?? throw new EditorException(sprintf('"%s" has no <nav epub:type="toc">.', $file->name));
        $entries = [];
        $list = $this->tocList($file, $toc);
        if ($list !== null) {
            $this->readNavList($copy, $file->name, $list, 1, $entries, $marked);
        }

        return $entries;
    }

    private function readNavList(EpubWorkingCopy $copy, string $self, \DOMElement $list, int $depth, array &$entries, int &$marked): void
    {
        foreach (EpubXmlNodes::childElements($list, 'li') as $item) {
            $label = null;
            foreach (EpubXmlNodes::childElements($item) as $child) {
                if ($child->localName === 'a' || $child->localName === 'span') {
                    $label = $child;
                    break;
                }
            }
            $href = $label?->localName === 'a' ? $label->getAttribute('href') : '';
            $entries[] = ['title' => $label === null ? '' : EpubXmlNodes::text($label), ...$this->target($copy, $self, $href), 'depth' => $depth];
            if ($label !== null && EpubXmlNodes::childElements($label) !== []) {
                ++$marked;
            }
            $sublist = EpubXmlNodes::childElements($item, 'ol')[0] ?? null;
            if ($sublist !== null) {
                $this->readNavList($copy, $self, $sublist, $depth + 1, $entries, $marked);
            }
        }
    }

    /**
     * @return list<array{title: string, path: ?string, fragment: ?string, depth: int, missing: bool}>
     */
    private function readNcx(EpubWorkingCopy $copy, EpubXmlFile $file): array
    {
        $map = $this->navMap($file);
        $entries = [];
        $this->readNavPoints($copy, $file, $map, 1, $entries);

        return $entries;
    }

    private function readNavPoints(EpubWorkingCopy $copy, EpubXmlFile $file, \DOMElement $parent, int $depth, array &$entries): void
    {
        foreach (EpubXmlNodes::childElements($parent, 'navPoint') as $point) {
            $label = $file->xpath->query('*[local-name()="navLabel"]/*[local-name()="text"]', $point)->item(0);
            $content = EpubXmlNodes::childElements($point, 'content')[0] ?? null;
            $entries[] = [
                'title' => $label === null ? '' : EpubXmlNodes::text($label),
                ...$this->target($copy, $file->name, $content?->getAttribute('src') ?? ''),
                'depth' => $depth,
            ];
            $this->readNavPoints($copy, $file, $point, $depth + 1, $entries);
        }
    }

    private function navMap(EpubXmlFile $file): \DOMElement
    {
        $map = $file->xpath->query('/*[local-name()="ncx"]/*[local-name()="navMap"]')->item(0);
        if (!$map instanceof \DOMElement) {
            throw new EditorException(sprintf('"%s" has no navMap.', $file->name));
        }

        return $map;
    }

    /**
     * The target of an href written in $self: the entry name of the file (the one written when the book has no such
     * file) and the fragment. No path for an empty href or a URL outside the book.
     *
     * @return array{path: ?string, fragment: ?string, missing: bool}
     */
    private function target(EpubWorkingCopy $copy, string $self, string $href): array
    {
        $href = trim($href);
        if ($href === '' || preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $href)) {
            return ['path' => null, 'fragment' => null, 'missing' => false];
        }
        $hash = strpos($href, '#');
        $fragment = $hash === false ? '' : rawurldecode(substr($href, $hash + 1));
        $file = $hash === false ? $href : substr($href, 0, $hash);
        $path = $file === '' ? $self : EpubPackage::resolveHref(EpubPackage::dirname($self), $file);
        $name = $copy->resolve($path);

        return ['path' => $name ?? $path, 'fragment' => $fragment === '' ? null : $fragment, 'missing' => $name === null];
    }

    private static function isPage(array $item): bool
    {
        return in_array($item['media_type'], self::PAGE_MEDIA_TYPES, true)
            || ($item['media_type'] === '' && in_array(strtolower(pathinfo($item['path'], PATHINFO_EXTENSION)), self::PAGE_EXTENSIONS, true));
    }

    // Writing

    /**
     * @param list<array{title: string, path: string, fragment?: ?string, depth: int, heading_index?: ?int, heading_text?: ?string}> $entries
     *
     * @return list<array{title: string, path: string, fragment: ?string, depth: int, heading_index: ?int, heading_text: ?string, missing: bool}>
     */
    private function validEntries(EpubWorkingCopy $copy, array $entries): array
    {
        if ($entries === []) {
            throw new EditorException('The table of contents needs at least one entry.');
        }
        $valid = [];
        $previous = 0;
        foreach ($entries as $position => $entry) {
            $title = trim(preg_replace('/\s+/u', ' ', (string) ($entry['title'] ?? '')) ?? '');
            $label = $title !== '' ? sprintf('"%s"', $title) : sprintf('number %d', $position + 1);
            $depth = (int) ($entry['depth'] ?? 0);
            if ($depth < 1 || $depth > $previous + 1 || $depth > self::MAX_DEPTH) {
                throw new EditorException(sprintf('The entry %s is nested deeper than the entry before it allows.', $label));
            }
            if ($title === '') {
                throw new EditorException(sprintf('The entry %s has no title.', $label));
            }
            $path = trim((string) ($entry['path'] ?? ''));
            if ($path === '') {
                throw new EditorException(sprintf('The entry %s has no target: choose a file.', $label));
            }
            // A file the book does not have is written as it is: only a name of the book, never ".." or "/x"
            $name = $copy->resolve($path);
            if ($name === null && EpubPackage::resolveHref('', $path) !== $path) {
                throw new EditorException(sprintf('The target of the entry %s is not a file of the book.', $label));
            }
            $fragment = trim((string) ($entry['fragment'] ?? ''));
            $headingIndex = $entry['heading_index'] ?? null;
            if ($headingIndex !== null && ($name === null || $fragment === '')) {
                throw new EditorException(sprintf('The entry %s points to a heading without a file or an id.', $label));
            }
            $valid[] = [
                'title' => $title,
                'path' => $name ?? $path,
                'fragment' => $fragment === '' ? null : $fragment,
                'depth' => $depth,
                'heading_index' => $headingIndex,
                'heading_text' => $headingIndex === null ? null : ($entry['heading_text'] ?? null),
                'missing' => $name === null,
            ];
            $previous = $depth;
        }

        return $valid;
    }

    /**
     * The ids to add to headings, page by page.
     *
     * @return array<string, array<int, array{id: string, text: ?string}>> path => heading index => id
     */
    private function headingIds(array $entries): array
    {
        $pages = [];
        foreach ($entries as $entry) {
            if ($entry['heading_index'] === null) {
                continue;
            }
            $current = $pages[$entry['path']][$entry['heading_index']] ?? null;
            if ($current !== null && $current['id'] !== $entry['fragment']) {
                throw new EditorException(sprintf('Two entries give the same heading of "%s" two ids.', $entry['path']));
            }
            $pages[$entry['path']][$entry['heading_index']] = ['id' => $entry['fragment'], 'text' => $entry['heading_text']];
        }

        return $pages;
    }

    /**
     * The entries as a tree: each one with its children.
     *
     * @return list<array<string, mixed>>
     */
    private function tree(array $entries, int &$position, int $depth = 1): array
    {
        $nodes = [];
        while ($position < count($entries) && $entries[$position]['depth'] === $depth) {
            $node = $entries[$position++];
            $node['children'] = $this->tree($entries, $position, $depth + 1);
            $nodes[] = $node;
        }

        return $nodes;
    }

    /**
     * Replaces the list of the <nav epub:type="toc"> where it is (tocList()), indented like the file (its old list, or
     * the elements of the nav); a file written on one line gets a list on one line.
     */
    private function writeNav(EpubXmlFile $file, array $tree): void
    {
        $toc = $this->tocNav($file) ?? throw new EditorException(sprintf('"%s" has no <nav epub:type="toc">: add one to it first.', $file->name));
        $old = $this->tocList($file, $toc);
        $children = EpubXmlNodes::childElements($toc);
        $indent = self::lastLine(EpubXmlNodes::indentation($old ?? (end($children) ?: $toc)));
        if ($old === null && $children === [] && $indent !== null) {
            // An empty nav: one step inside it
            $indent .= self::step($indent, null);
        }
        $firstItem = $old === null ? null : (EpubXmlNodes::childElements($old, 'li')[0] ?? null);
        $step = self::step($indent, $firstItem === null ? null : self::lastLine(EpubXmlNodes::indentation($firstItem)));

        $list = $this->navList($toc, $tree, EpubPackage::dirname($file->name), $indent, $step);
        if ($old !== null) {
            $old->parentNode->replaceChild($list, $old);
        } elseif ($children !== []) {
            EpubXmlNodes::insertAfter($list, end($children));
        } else {
            // Only white space inside: replaced, libxml would merge new white space into it
            while ($toc->firstChild !== null) {
                $toc->removeChild($toc->firstChild);
            }
            self::whitespace($toc, $indent === null ? null : "\n" . $indent);
            $toc->appendChild($list);
            self::whitespace($toc, $indent === null ? null : "\n" . substr($indent, 0, -strlen($step)));
        }
    }

    private function navList(\DOMElement $like, array $nodes, string $dir, ?string $indent, string $step): \DOMElement
    {
        $list = EpubXmlNodes::element($like, 'ol');
        foreach ($nodes as $node) {
            self::whitespace($list, $indent === null ? null : "\n" . $indent . $step);
            $item = EpubXmlNodes::element($like, 'li');
            $link = EpubXmlNodes::element($like, 'a', $node['title']);
            $link->setAttribute('href', self::href($dir, $node));
            $item->appendChild($link);
            if ($node['children'] !== []) {
                $inner = $indent === null ? null : $indent . $step . $step;
                self::whitespace($item, $inner === null ? null : "\n" . $inner);
                $item->appendChild($this->navList($like, $node['children'], $dir, $inner, $step));
                self::whitespace($item, $indent === null ? null : "\n" . $indent . $step);
            }
            $list->appendChild($item);
        }
        self::whitespace($list, $indent === null ? null : "\n" . $indent);

        return $list;
    }

    /**
     * Writes the navPoints of the navMap again, and dtb:depth.
     */
    private function writeNcx(EpubXmlFile $file, array $tree, int $depth): void
    {
        $map = $this->navMap($file);
        $points = EpubXmlNodes::childElements($map, 'navPoint');
        $indent = self::lastLine(EpubXmlNodes::indentation($map));
        $first = $points === [] ? null : self::lastLine(EpubXmlNodes::indentation($points[0]));
        $step = self::step($indent, $first);
        foreach ($points as $point) {
            EpubXmlNodes::remove($point);
        }
        // The white space before </navMap> goes, and comes back after the new navPoints
        if ($map->lastChild instanceof \DOMText && trim($map->lastChild->data) === '') {
            $map->removeChild($map->lastChild);
        }
        // The ids still in the file (page targets...) are not given to a navPoint
        $ids = [];
        foreach ($file->xpath->query('//@id') as $attribute) {
            $ids[$attribute->nodeValue] = true;
        }
        $order = 0;
        foreach ($tree as $node) {
            $this->appendNavPoint($map, $node, EpubPackage::dirname($file->name), $indent === null ? null : $indent . $step, $step, $order, $ids);
        }
        self::whitespace($map, $indent === null ? null : "\n" . $indent);
        $this->setNcxDepth($file, $depth);
    }

    /**
     * @param array<string, true> $ids
     */
    private function appendNavPoint(\DOMElement $parent, array $node, string $dir, ?string $indent, string $step, int &$order, array &$ids): void
    {
        $line = static fn (?string $indentation): ?string => $indentation === null ? null : "\n" . $indentation;
        $inner = $indent === null ? null : $indent . $step;
        ++$order;
        $id = 'navPoint-' . $order;
        for ($suffix = 2; isset($ids[$id]); ++$suffix) {
            $id = 'navPoint-' . $order . '-' . $suffix;
        }
        $ids[$id] = true;

        $point = EpubXmlNodes::element($parent, 'navPoint');
        $point->setAttribute('id', $id);
        $point->setAttribute('playOrder', (string) $order);
        $label = EpubXmlNodes::element($parent, 'navLabel');
        self::whitespace($label, $line($inner === null ? null : $inner . $step));
        $label->appendChild(EpubXmlNodes::element($parent, 'text', $node['title']));
        self::whitespace($label, $line($inner));
        self::whitespace($point, $line($inner));
        $point->appendChild($label);
        self::whitespace($point, $line($inner));
        $content = EpubXmlNodes::element($parent, 'content');
        $content->setAttribute('src', self::href($dir, $node));
        $point->appendChild($content);
        foreach ($node['children'] as $child) {
            $this->appendNavPoint($point, $child, $dir, $inner, $step, $order, $ids);
        }
        self::whitespace($point, $line($indent));

        self::whitespace($parent, $line($indent));
        $parent->appendChild($point);
    }

    private function setNcxDepth(EpubXmlFile $file, int $depth): void
    {
        $head = $file->xpath->query('/*[local-name()="ncx"]/*[local-name()="head"]')->item(0);
        if (!$head instanceof \DOMElement) {
            return;
        }
        foreach (EpubXmlNodes::childElements($head, 'meta') as $meta) {
            if ($meta->getAttribute('name') === 'dtb:depth') {
                if ($meta->getAttribute('content') !== (string) $depth) {
                    $meta->setAttribute('content', (string) $depth);
                }

                return;
            }
        }
        $meta = EpubXmlNodes::element($head, 'meta');
        $meta->setAttribute('name', 'dtb:depth');
        $meta->setAttribute('content', (string) $depth);
        $children = EpubXmlNodes::childElements($head);
        if ($children !== []) {
            EpubXmlNodes::insertAfter($meta, end($children));
        } else {
            $head->appendChild($meta);
        }
    }

    /**
     * The href of an entry from a file in $dir: relative, with the fragment (as it is when it has nothing a URL
     * cannot hold, else encoded).
     */
    private static function href(string $dir, array $node): string
    {
        $href = EpubPackage::relativeHref($dir, $node['path']);
        if ($node['fragment'] === null) {
            return $href;
        }

        return $href . '#' . (preg_match('/^[^\s#%"<>\\\\^`{|}]+$/u', $node['fragment']) ? $node['fragment'] : rawurlencode($node['fragment']));
    }

    private static function whitespace(\DOMElement $parent, ?string $text): void
    {
        if ($text !== null) {
            $parent->appendChild($parent->ownerDocument->createTextNode($text));
        }
    }

    /**
     * The indentation of a line break and its indentation ("\n    " gives "    "); null when it has no line break (a
     * file written on one line).
     */
    private static function lastLine(?string $whitespace): ?string
    {
        if ($whitespace === null || !str_contains($whitespace, "\n")) {
            return null;
        }

        return substr($whitespace, strrpos($whitespace, "\n") + 1);
    }

    /**
     * One step of indentation: what an inner line has more than $indent, else two spaces (a tab in a file indented
     * with tabs).
     */
    private static function step(?string $indent, ?string $inner): string
    {
        if ($indent !== null && $inner !== null && strlen($inner) > strlen($indent) && str_starts_with($inner, $indent)) {
            return substr($inner, strlen($indent));
        }

        return str_contains((string) $indent, "\t") ? "\t" : '  ';
    }
}
