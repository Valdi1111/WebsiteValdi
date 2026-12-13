<?php

namespace App\BooksBundle\Service\Editor;

use App\BooksBundle\Entity\Book;
use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Exception\EditorFilesNotWellFormedException;
use App\BooksBundle\Exception\EditorNotFoundException;
use App\BooksBundle\Model\Epub\EpubEncryption;
use App\BooksBundle\Model\Epub\EpubPackage;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Model\Epub\EpubXmlFile;

/**
 * The file operations of the EPUB editor, like Sigil's (README §6.10): add or import files, a new XHTML file,
 * delete, the order of the spine, the cover, rename and move with the references updated.
 *
 * Each one is a change made on the server (BookEditor::change(): under the book's lock, the list of entries stored
 * back into the session, the open tabs told what was written, added, renamed and deleted), and keeps the package
 * document in step: its manifest, spine, guide and cover marks. Everything is checked before anything is changed.
 *
 * The package document, the navigation document and encryption.xml are changed with DOM (EpubXmlFile: they are
 * written only when they changed). A rename changes the references of every file as text, href by href
 * (EpubReferences), so the other bytes of each file stay as they were.
 */
class BookFileOperations
{
    /** Files sent in one upload at most: PHP's max_file_uploads (20 by default) drops the others without a word */
    public const int MAX_UPLOAD_FILES = 20;

    /** Largest file added at once: the editor serves a file whole (BookEditor::MAX_SERVED_BYTES) */
    public const int MAX_FILE_BYTES = BookEditor::MAX_SERVED_BYTES;

    /** Extensions of the same kind of file: a rename may change one into another */
    private const array EXTENSION_FAMILIES = ['xhtml' => 'xhtml', 'html' => 'xhtml', 'htm' => 'xhtml', 'jpg' => 'jpeg', 'jpeg' => 'jpeg'];

    /** Media types of the files that may be in the spine */
    private const array SPINE_MEDIA_TYPES = ['application/xhtml+xml', 'text/html', 'image/svg+xml'];

    public function __construct(
        private readonly BookEditor      $editor,
        private readonly EpubWorkspace   $workspace,
        private readonly EpubReferences  $references,
    ) {
    }

    /**
     * Adds files (an upload): each one gets a manifest item (a unique id, its media type from its extension), an
     * XHTML file also an itemref in the spine, after the file $after when it is in the spine, else at the end.
     *
     * @param list<array{name: string, content: string}> $files the names are paths in the book ("OEBPS/Images/a.png")
     *
     * @return array{result: array{added: list<string>}, changed: list<array{path: string, etag: string}>, added: list<string>, renamed: list<array{from: string, to: string}>, deleted: list<string>, state: array}
     *
     * @throws EditorException a name that cannot be used, a kind of file the editor does not know, too many or too large files
     */
    public function add(Book $book, array $files, ?string $after = null): array
    {
        return $this->editor->change($book, 'add', fn (EpubWorkingCopy $copy, ?EpubPackage $package): array => [
            'added' => $this->addFiles($copy, self::requirePackage($package), $files, $after),
        ]);
    }

    /**
     * A new XHTML file from a minimal page of the book's version (EPUB 3: <!DOCTYPE html> with xmlns:epub; EPUB 2:
     * XHTML 1.1), in the language of the book, added like add() does.
     *
     * @return array{result: array{added: list<string>}, changed: list<array{path: string, etag: string}>, added: list<string>, renamed: list<array{from: string, to: string}>, deleted: list<string>, state: array}
     */
    public function newXhtml(Book $book, string $path, ?string $after = null): array
    {
        return $this->editor->change($book, 'new-xhtml', function (EpubWorkingCopy $copy, ?EpubPackage $package) use ($path, $after): array {
            $package = self::requirePackage($package);
            if ((self::EXTENSION_FAMILIES[strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? null) !== 'xhtml') {
                throw new EditorException(sprintf('"%s": an XHTML file ends with .xhtml (or .html).', $path));
            }

            return ['added' => $this->addFiles($copy, $package, [['name' => $path, 'content' => self::xhtmlTemplate($package, $path)]], $after)];
        });
    }

    /**
     * What a delete would leave: the references to the files in the other files (links, images, style sheets,
     * entries of the table of contents). Nothing is changed.
     *
     * @param list<string> $paths
     *
     * @return array{files: list<string>, references: list<array{path: string, line: int, href: string, target: string}>, skipped: list<array{path: string, reason: string}>}
     *
     * @throws EditorException|EditorNotFoundException a file that cannot be deleted, or that the book does not have
     */
    public function deletePreview(Book $book, array $paths): array
    {
        return $this->editor->inspect($book, function (EpubWorkingCopy $copy, ?EpubPackage $package) use ($paths): array {
            $names = $this->namesToDelete($copy, self::requirePackage($package), $paths);

            return ['files' => $names] + $this->references->referencesTo($copy, $package, $names);
        });
    }

    /**
     * Deletes files: their entries, their manifest items, their itemrefs, the guide references and the landmarks
     * of the navigation document that point to them, the cover marks they had (EPUB 2's <meta name="cover">; EPUB
     * 3's cover-image goes with the item), and their encryption.xml entry for an obfuscated font. The references
     * left in the other files stay as they are (deletePreview() lists them).
     *
     * Refused: mimetype, META-INF/container.xml and encryption.xml, the package document, the navigation document
     * of an EPUB 3 book (required) and the NCX of an EPUB 2 book (its table of contents); a delete that would leave
     * no page in the spine.
     *
     * @param list<string> $paths
     *
     * @return array{result: array{deleted: list<string>, warnings: list<string>}, changed: list<array{path: string, etag: string}>, added: list<string>, renamed: list<array{from: string, to: string}>, deleted: list<string>, state: array}
     */
    public function delete(Book $book, array $paths): array
    {
        return $this->editor->change($book, 'delete', function (EpubWorkingCopy $copy, ?EpubPackage $package) use ($paths): array {
            $package = self::requirePackage($package);
            $names = $this->namesToDelete($copy, $package, $paths);
            $deleted = array_fill_keys($names, true);
            $warnings = [];
            $opfDir = $package->getOpfDir();
            $resolves = static fn (string $baseDir, string $href): bool => isset($deleted[$copy->resolve(EpubPackage::resolveHref($baseDir, $href)) ?? '']);

            // Everything is loaded and changed in memory first: a file that cannot be loaded stops the delete
            // before anything is written
            $opf = EpubXmlFile::load($copy, $package->opfPath);
            $ids = [];
            foreach (self::query($opf, '/*[local-name()="package"]/*[local-name()="manifest"]/*[local-name()="item"]') as $item) {
                if ($item->getAttribute('href') !== '' && $resolves($opfDir, $item->getAttribute('href'))) {
                    $ids[$item->getAttribute('id')] = true;
                    self::removeElement($item);
                }
            }
            foreach (self::query($opf, '/*[local-name()="package"]/*[local-name()="spine"]/*[local-name()="itemref"]') as $itemref) {
                if (isset($ids[trim($itemref->getAttribute('idref'))])) {
                    self::removeElement($itemref);
                }
            }
            $spine = self::query($opf, '/*[local-name()="package"]/*[local-name()="spine"]')[0] ?? null;
            if ($spine !== null && isset($ids[trim($spine->getAttribute('toc'))])) {
                $spine->removeAttribute('toc');
            }
            foreach (self::query($opf, '/*[local-name()="package"]/*[local-name()="guide"]/*[local-name()="reference"]') as $reference) {
                if ($resolves($opfDir, $reference->getAttribute('href'))) {
                    self::removeElement($reference);
                }
            }
            foreach (self::query($opf, '/*[local-name()="package"]/*[local-name()="metadata"]//*[local-name()="meta"][@name="cover"]') as $meta) {
                if (isset($ids[trim($meta->getAttribute('content'))])) {
                    self::removeElement($meta);
                }
            }

            $nav = null;
            $navPath = EpubReferences::navPath($copy, $package);
            if ($navPath !== null) {
                try {
                    $nav = EpubXmlFile::load($copy, $navPath);
                    $navDir = EpubPackage::dirname($navPath);
                    foreach (self::query($nav, '//*[local-name()="nav"][contains(concat(" ", normalize-space(@*[local-name()="type"]), " "), " landmarks ")]//*[local-name()="a"]') as $link) {
                        if ($resolves($navDir, $link->getAttribute('href'))) {
                            $item = $link->parentNode;
                            self::removeElement($item instanceof \DOMElement && $item->localName === 'li' ? $item : $link);
                        }
                    }
                } catch (EditorException $e) {
                    $nav = null;
                    $warnings[] = sprintf('The landmarks of "%s" were left as they are: %s', $navPath, $e->getMessage());
                }
            }

            $encryption = null;
            $encryptionEmpty = false;
            $encryptionPath = $copy->resolve(EpubEncryption::PATH);
            if ($encryptionPath !== null) {
                try {
                    $encryption = EpubXmlFile::load($copy, $encryptionPath);
                    $data = self::query($encryption, '//*[local-name()="EncryptedData"]');
                    $left = count($data);
                    foreach ($data as $encrypted) {
                        $reference = self::query($encryption, './/*[local-name()="CipherReference"]', $encrypted)[0] ?? null;
                        if ($reference !== null && $resolves('', $reference->getAttribute('URI'))) {
                            self::removeElement($encrypted);
                            --$left;
                        }
                    }
                    // Nothing obfuscated any more: the file has no reason to stay
                    $encryptionEmpty = $encryption->isChanged() && $left === 0;
                } catch (EditorException $e) {
                    $encryption = null;
                    $warnings[] = sprintf('"%s" was left as it is: %s', EpubEncryption::PATH, $e->getMessage());
                }
            }

            $opf->save($copy);
            $nav?->save($copy);
            foreach ($names as $name) {
                $copy->remove($name);
            }
            if ($encryptionEmpty) {
                $copy->remove((string) $encryptionPath);
                $names[] = (string) $encryptionPath;
            } else {
                $encryption?->save($copy);
            }

            return ['deleted' => $names, 'warnings' => $warnings];
        });
    }

    /**
     * What a rename (or a move) would change, nothing written: the files whose references change and how many, the
     * files that are not well-formed (the rename is refused while there are any), the files not read.
     *
     * @param list<array{from: string, to: string}> $renames
     *
     * @return array{renames: list<array{from: string, to: string}>, files: list<array{path: string, references: int}>, not_well_formed: list<array{path: string, line: ?int, message: string}>, skipped: list<array{path: string, reason: string}>}
     *
     * @throws EditorException|EditorNotFoundException a name that cannot be used, a file that cannot be renamed
     */
    public function renamePreview(Book $book, array $renames): array
    {
        return $this->editor->inspect($book, function (EpubWorkingCopy $copy, ?EpubPackage $package) use ($renames): array {
            $map = $this->checkRenames($copy, self::requirePackage($package), $renames);
            $plan = $this->references->planRename($copy, $package, $map);

            return ['renames' => self::pairs($map)] + array_diff_key($plan, ['edits' => true]);
        });
    }

    /**
     * Renames (or moves) files, and changes every reference to them in the other files (XHTML href, src,
     * xlink:href, poster, data and srcset, CSS url() and @import, the manifest, the guide, the NCX, the navigation
     * document, encryption.xml), and the relative references of a file that moves to another folder. Fragments are
     * kept. Refused when a file to change is not well-formed (EditorFilesNotWellFormedException, with the list).
     *
     * The anchors of the readers' bookmarks, notes and positions follow at the next Save (BookEditor::save()).
     *
     * @param list<array{from: string, to: string}> $renames
     *
     * @return array{result: array{renamed: list<array{from: string, to: string}>, files: list<array{path: string, references: int}>}, changed: list<array{path: string, etag: string}>, added: list<string>, renamed: list<array{from: string, to: string}>, deleted: list<string>, state: array}
     */
    public function rename(Book $book, array $renames): array
    {
        return $this->editor->change($book, 'rename', function (EpubWorkingCopy $copy, ?EpubPackage $package) use ($renames): array {
            $map = $this->checkRenames($copy, self::requirePackage($package), $renames);
            $plan = $this->references->planRename($copy, $package, $map);
            if ($plan['not_well_formed'] !== []) {
                throw new EditorFilesNotWellFormedException($plan['not_well_formed']);
            }
            // The references first, under the old names; then the files take their new names (and the written
            // names follow them)
            foreach ($plan['edits'] as $name => $edits) {
                $copy->write($name, EpubReferences::apply((string) $copy->read($name), $edits));
            }
            foreach ($map as $from => $to) {
                $copy->rename($from, $to);
            }

            return ['renamed' => self::pairs($map), 'files' => $plan['files']];
        });
    }

    /**
     * The spine as given, in its order: the files of the manifest that are read in the book, each one linear or
     * not. The itemrefs of the files already there are moved (they keep their id and properties), the others are
     * made; a file left out leaves the spine. Itemrefs that name no manifest item, or a manifest item without a
     * file, stay where they were (after the itemref before them that stays), since the page cannot send them.
     *
     * @param list<array{path: string, linear: bool}> $spine
     *
     * @return array{result: array{spine: list<string>}, changed: list<array{path: string, etag: string}>, added: list<string>, renamed: list<array{from: string, to: string}>, deleted: list<string>, state: array}
     */
    public function setSpine(Book $book, array $spine): array
    {
        return $this->editor->change($book, 'spine', function (EpubWorkingCopy $copy, ?EpubPackage $package) use ($spine): array {
            $package = self::requirePackage($package);
            // The page sends the whole spine: a page already there stays whatever its media type (a cover page
            // declared "text/x-oeb1-document"), or no page of such a book could move
            $inSpine = array_flip(array_column($package->spine, 'idref'));
            $wanted = [];
            foreach ($spine as ['path' => $path, 'linear' => $linear]) {
                $name = $copy->resolve($path) ?? throw new EditorNotFoundException(sprintf('The book has no file "%s".', $path));
                $item = $package->findItemByPath($name) ?? throw new EditorException(sprintf('"%s" is not in the manifest: it cannot be in the spine.', $name));
                if (!isset($inSpine[$item['id']]) && !in_array($item['media_type'], self::SPINE_MEDIA_TYPES, true)) {
                    throw new EditorException(sprintf('"%s" is not a page (XHTML or SVG): it cannot be in the spine.', $name));
                }
                if (isset($wanted[$item['id']])) {
                    throw new EditorException(sprintf('"%s" is twice in the spine.', $name));
                }
                $wanted[$item['id']] = ['name' => $name, 'linear' => $linear];
            }

            $opf = EpubXmlFile::load($copy, $package->opfPath);
            $spineElement = self::query($opf, '/*[local-name()="package"]/*[local-name()="spine"]')[0]
                ?? throw new EditorException('The package document has no spine.');
            $existing = [];
            // The itemrefs the page does not show, so cannot send (no manifest item, or a manifest item without a
            // file), stay where they are: after the itemref before them that stays in the spine, else first
            $first = [];
            $following = [];
            $previous = null;
            foreach (self::query($opf, '*[local-name()="itemref"]', $spineElement) as $itemref) {
                $idref = trim($itemref->getAttribute('idref'));
                $item = $package->manifest[$idref] ?? null;
                if ($item !== null && $copy->resolve($item['path']) !== null) {
                    $existing[$idref][] = $itemref;
                    if (isset($wanted[$idref])) {
                        $previous = $idref;
                    }
                } elseif ($previous === null) {
                    $first[] = $itemref;
                } else {
                    $following[$previous][] = $itemref;
                }
            }
            $ordered = $first;
            foreach ($wanted as $id => ['linear' => $linear]) {
                $itemref = ($existing[$id] ?? []) !== [] ? array_shift($existing[$id]) : self::newElement($spineElement, 'itemref', ['idref' => (string) $id]);
                if (!$linear) {
                    $itemref->setAttribute('linear', 'no');
                } elseif (strtolower(trim($itemref->getAttribute('linear'))) === 'no') {
                    $itemref->removeAttribute('linear');
                }
                $ordered[] = $itemref;
                array_push($ordered, ...($following[$id] ?? []));
            }
            self::reorderChildren($spineElement, 'itemref', $ordered);
            $opf->save($copy);

            return ['spine' => array_column(array_values($wanted), 'name')];
        });
    }

    /**
     * Makes an image the cover: EPUB 3's cover-image property (taken from the image that had it), and EPUB 2's
     * <meta name="cover" content="id"> when the book has one, or is an EPUB 2.
     *
     * @return array{result: array{cover: string}, changed: list<array{path: string, etag: string}>, added: list<string>, renamed: list<array{from: string, to: string}>, deleted: list<string>, state: array}
     */
    public function setCover(Book $book, string $path): array
    {
        return $this->editor->change($book, 'cover', function (EpubWorkingCopy $copy, ?EpubPackage $package) use ($path): array {
            $package = self::requirePackage($package);
            $name = $copy->resolve($path) ?? throw new EditorNotFoundException(sprintf('The book has no file "%s".', $path));
            $item = $package->findItemByPath($name) ?? throw new EditorException(sprintf('"%s" is not in the manifest.', $name));
            if (!str_starts_with($item['media_type'], 'image/')) {
                throw new EditorException(sprintf('"%s" is not an image.', $name));
            }

            $opf = EpubXmlFile::load($copy, $package->opfPath);
            if ($package->isEpub3()) {
                foreach (self::query($opf, '/*[local-name()="package"]/*[local-name()="manifest"]/*[local-name()="item"]') as $element) {
                    $properties = preg_split('/\s+/', trim($element->getAttribute('properties')), -1, PREG_SPLIT_NO_EMPTY) ?: [];
                    $isCover = $element->getAttribute('id') === $item['id'];
                    $kept = array_values(array_filter($properties, static fn (string $property): bool => $property !== 'cover-image'));
                    if ($isCover) {
                        $kept[] = 'cover-image';
                    }
                    if ($kept !== $properties) {
                        $kept === [] ? $element->removeAttribute('properties') : $element->setAttribute('properties', implode(' ', $kept));
                    }
                }
            }
            $metas = self::query($opf, '/*[local-name()="package"]/*[local-name()="metadata"]//*[local-name()="meta"][@name="cover"]');
            foreach ($metas as $meta) {
                $meta->setAttribute('content', $item['id']);
            }
            $metadata = self::query($opf, '/*[local-name()="package"]/*[local-name()="metadata"]')[0] ?? null;
            if ($metas === [] && !$package->isEpub3() && $metadata !== null) {
                self::insertElement($metadata, self::newElement($metadata, 'meta', ['name' => 'cover', 'content' => $item['id']]));
            }
            $opf->save($copy);

            return ['cover' => $name];
        });
    }

    /**
     * Adds files to the working copy and to the package document (add(), newXhtml()).
     *
     * @param list<array{name: string, content: string}> $files
     *
     * @return list<string> the names added
     */
    private function addFiles(EpubWorkingCopy $copy, EpubPackage $package, array $files, ?string $after): array
    {
        if ($files === []) {
            throw new EditorException('No file to add.');
        }
        $entries = $copy->getEntries();
        if (count($entries) + count($files) > $this->workspace->getMaxEntries()) {
            throw new EditorException(sprintf('A book in the editor has at most %d files.', $this->workspace->getMaxEntries()));
        }
        $total = 0;
        foreach ($entries as $entry) {
            $total += max(0, (int) @filesize($copy->getDir() . '/' . $entry['name']));
        }

        $names = [];
        $taken = [];
        $takenFolders = [];
        foreach ($files as ['name' => $path, 'content' => $content]) {
            $name = $copy->checkNewName($path);
            $key = mb_strtolower($name);
            if (isset($taken[$key])) {
                throw new EditorException(sprintf('"%s" is given twice.', $name));
            }
            // A file and a folder with one name, whichever comes first: an earlier file as a folder of this one, or
            // this one as a folder of an earlier file
            if (isset($takenFolders[$key])) {
                throw new EditorException(sprintf('"%s" would be both a file and a folder.', $name));
            }
            foreach (EpubWorkspace::foldersOf($name) as $folder) {
                if (isset($taken[mb_strtolower($folder)])) {
                    throw new EditorException(sprintf('"%s" would be both a file and a folder.', $folder));
                }
                $takenFolders[mb_strtolower($folder)] = true;
            }
            $taken[$key] = true;
            $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (EpubTreeBuilder::guessMediaType($name) === 'application/octet-stream' || in_array($extension, ['opf', 'ncx'], true)) {
                throw new EditorException(sprintf('"%s": the editor adds pages (.xhtml), style sheets, images, fonts, audio, video and text files, not ".%s" files.', $name, $extension));
            }
            if (strlen($content) > self::MAX_FILE_BYTES) {
                throw new EditorException(sprintf('"%s" is too large (%d MB at most).', $name, self::MAX_FILE_BYTES / 1024 / 1024));
            }
            $total += strlen($content);
            $names[] = $name;
        }
        if ($total > $this->workspace->getMaxTotalBytes()) {
            throw new EditorException(sprintf('The book would be larger than %d MB once extracted.', $this->workspace->getMaxTotalBytes() / 1024 / 1024));
        }

        $opf = EpubXmlFile::load($copy, $package->opfPath);
        $manifest = self::query($opf, '/*[local-name()="package"]/*[local-name()="manifest"]')[0]
            ?? throw new EditorException('The package document has no manifest.');
        $spine = self::query($opf, '/*[local-name()="package"]/*[local-name()="spine"]')[0] ?? null;
        $ids = [];
        foreach (self::query($opf, '//*[@id]') as $element) {
            $ids[$element->getAttribute('id')] = true;
        }
        // The new pages go after the page given, in their order, else at the end of the spine
        $anchor = null;
        $afterName = $after !== null ? $copy->resolve($after) : null;
        $afterItem = $afterName !== null ? $package->findItemByPath($afterName) : null;
        if ($spine !== null && $afterItem !== null) {
            foreach (self::query($opf, '*[local-name()="itemref"]', $spine) as $itemref) {
                if (trim($itemref->getAttribute('idref')) === $afterItem['id']) {
                    $anchor = $itemref;
                    break;
                }
            }
        }
        foreach ($names as $name) {
            $id = self::uniqueId($name, $ids);
            $ids[$id] = true;
            $mediaType = self::manifestMediaType($name, $package->isEpub3());
            self::insertElement($manifest, self::newElement($manifest, 'item', [
                'id' => $id,
                'href' => EpubPackage::relativeHref($package->getOpfDir(), $name),
                'media-type' => $mediaType,
            ]));
            if ($spine !== null && $mediaType === 'application/xhtml+xml') {
                $itemref = self::newElement($spine, 'itemref', ['idref' => $id]);
                self::insertElement($spine, $itemref, $anchor);
                $anchor = $anchor !== null ? $itemref : null;
            }
        }

        foreach ($files as $index => ['content' => $content]) {
            $copy->add($names[$index], $content);
        }
        $opf->save($copy);

        return $names;
    }

    /**
     * The entries to delete, checked: each one exists and may be deleted, and the spine keeps a page.
     *
     * @param list<string> $paths
     *
     * @return list<string>
     */
    private function namesToDelete(EpubWorkingCopy $copy, EpubPackage $package, array $paths): array
    {
        if ($paths === []) {
            throw new EditorException('No file to delete.');
        }
        $names = [];
        foreach ($paths as $path) {
            $name = $copy->resolve($path) ?? throw new EditorNotFoundException(sprintf('The book has no file "%s".', $path));
            $reason = self::cannotDelete($copy, $package, $name);
            if ($reason !== null) {
                throw new EditorException($reason);
            }
            $names[$name] = true;
        }
        // The spine keeps a page: Save would write a spine with nothing to read. Itemrefs of pages without a file
        // count for neither side
        $removed = 0;
        $left = 0;
        foreach ($package->spine as ['idref' => $idref]) {
            $page = isset($package->manifest[$idref]) ? $copy->resolve($package->manifest[$idref]['path']) : null;
            if ($page !== null && isset($names[$page])) {
                ++$removed;
            } elseif ($page !== null) {
                ++$left;
            }
        }
        if ($removed > 0 && $left === 0) {
            throw new EditorException('The spine would have no page left: a book needs at least one to read. Add another page to the spine first.');
        }

        return array_keys($names);
    }

    private static function cannotDelete(EpubWorkingCopy $copy, EpubPackage $package, string $name): ?string
    {
        if ($name === 'mimetype' || $name === 'META-INF/container.xml' || $name === EpubEncryption::PATH || $name === $package->opfPath) {
            return sprintf('"%s" is a file of the container itself: it cannot be deleted.', $name);
        }
        if ($name === EpubReferences::navPath($copy, $package)) {
            return sprintf('"%s" is the navigation document, which an EPUB 3 book must have: change its content instead.', $name);
        }
        $item = $package->findItemByPath($name);
        if (!$package->isEpub3() && $item !== null && ($item['id'] === $package->spineTocId || $item['media_type'] === 'application/x-dtbncx+xml')) {
            return sprintf('"%s" is the table of contents (NCX) of this EPUB 2 book: change its content instead.', $name);
        }

        return null;
    }

    /**
     * The renames, checked: each file exists and may be renamed, its new name is valid, keeps the kind of the file
     * and is free, in the list and on disk, and no two files get the same name.
     *
     * @param list<array{from: string, to: string}> $renames
     *
     * @return array<string, string> entry name => new name, without the names that do not change
     */
    private function checkRenames(EpubWorkingCopy $copy, EpubPackage $package, array $renames): array
    {
        $map = [];
        $taken = [];
        foreach ($renames as ['from' => $from, 'to' => $to]) {
            $name = $copy->resolve($from) ?? throw new EditorNotFoundException(sprintf('The book has no file "%s".', $from));
            if ($name === 'mimetype' || str_starts_with($name, 'META-INF/') || $name === $package->opfPath) {
                throw new EditorException(sprintf('"%s" is a file of the container itself: its name is fixed.', $name));
            }
            if (isset($map[$name])) {
                throw new EditorException(sprintf('"%s" is given twice.', $name));
            }
            $newName = $copy->checkNewName($to, $name);
            if ($newName === $name) {
                continue;
            }
            $family = static fn (string $path): string => self::EXTENSION_FAMILIES[$extension = strtolower(pathinfo($path, PATHINFO_EXTENSION))] ?? $extension;
            if ($family($newName) !== $family($name)) {
                throw new EditorException(sprintf('"%s": a rename keeps the extension of the file (".%s").', $newName, pathinfo($name, PATHINFO_EXTENSION)));
            }
            $key = mb_strtolower($newName);
            if (isset($taken[$key])) {
                throw new EditorException(sprintf('Two files cannot both be named "%s".', $newName));
            }
            $taken[$key] = true;
            $map[$name] = $newName;
        }
        foreach ($map as $newName) {
            foreach (EpubWorkspace::foldersOf($newName) as $folder) {
                if (isset($taken[mb_strtolower($folder)])) {
                    throw new EditorException(sprintf('"%s" would be both a file and a folder.', $folder));
                }
            }
        }
        if ($map === []) {
            throw new EditorException('Nothing to rename: the names are the same.');
        }
        // A rename writes the references first: the files must then be able to take their names on disk
        foreach ($map as $name => $newName) {
            $copy->checkRenameOnDisk((string) $name, $newName);
        }

        return $map;
    }

    /**
     * @param array<string, string> $map
     *
     * @return list<array{from: string, to: string}>
     */
    private static function pairs(array $map): array
    {
        $pairs = [];
        foreach ($map as $from => $to) {
            $pairs[] = ['from' => (string) $from, 'to' => $to];
        }

        return $pairs;
    }

    /**
     * @throws EditorException when the package document does not parse: none of the operations can keep it in step
     */
    private static function requirePackage(?EpubPackage $package): EpubPackage
    {
        return $package ?? throw new EditorException('The package document does not parse: fix it before adding, deleting or renaming files.');
    }

    /**
     * The media type of a new manifest item: XHTML for every page (.html too), and for the fonts of an EPUB 2 book
     * the types its reading systems know.
     */
    private static function manifestMediaType(string $name, bool $epub3): string
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        return match (true) {
            (self::EXTENSION_FAMILIES[$extension] ?? null) === 'xhtml' => 'application/xhtml+xml',
            !$epub3 && $extension === 'ttf' => 'application/x-font-ttf',
            !$epub3 && $extension === 'otf' => 'application/vnd.ms-opentype',
            !$epub3 && $extension === 'woff' => 'application/font-woff',
            default => EpubTreeBuilder::guessMediaType($name),
        };
    }

    /**
     * A manifest id for a new file, as Sigil makes them: its file name, made a valid XML name, unique in the package
     * document ("cover.jpg", then "cover.jpg_1"...).
     *
     * @param array<string, true> $ids the ids of the package document
     */
    private static function uniqueId(string $name, array $ids): string
    {
        $base = preg_replace('/[^A-Za-z0-9._\-]/', '_', basename($name)) ?? 'item';
        if (!preg_match('/^[A-Za-z_]/', $base)) {
            $base = 'x' . $base;
        }
        $id = $base;
        for ($suffix = 1; isset($ids[$id]); ++$suffix) {
            $id = $base . '_' . $suffix;
        }

        return $id;
    }

    /**
     * A minimal XHTML page for the book's version, in its language, titled with the name of the file.
     */
    private static function xhtmlTemplate(EpubPackage $package, string $name): string
    {
        $language = '';
        if ($package->metadata !== null) {
            $element = $package->xpath->query('*[local-name()="language"]', $package->metadata)->item(0);
            $language = $element !== null ? trim($element->textContent) : '';
        }
        $escape = static fn (string $text): string => htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
        $title = $escape(pathinfo($name, PATHINFO_FILENAME));
        if ($package->isEpub3()) {
            $lang = $language !== '' ? sprintf(' lang="%1$s" xml:lang="%1$s"', $escape($language)) : '';

            return <<<XHTML
                <?xml version="1.0" encoding="utf-8"?>
                <!DOCTYPE html>
                <html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops"{$lang}>
                <head>
                  <title>{$title}</title>
                </head>
                <body>
                  <p></p>
                </body>
                </html>

                XHTML;
        }
        $lang = $language !== '' ? sprintf(' xml:lang="%s"', $escape($language)) : '';

        return <<<XHTML
            <?xml version="1.0" encoding="utf-8"?>
            <!DOCTYPE html PUBLIC "-//W3C//DTD XHTML 1.1//EN" "http://www.w3.org/TR/xhtml11/DTD/xhtml11.dtd">
            <html xmlns="http://www.w3.org/1999/xhtml"{$lang}>
            <head>
              <title>{$title}</title>
            </head>
            <body>
              <p></p>
            </body>
            </html>

            XHTML;
    }

    /**
     * @return list<\DOMElement>
     */
    private static function query(EpubXmlFile $file, string $path, ?\DOMNode $context = null): array
    {
        $elements = [];
        foreach ($file->xpath->query($path, $context) ?: [] as $node) {
            if ($node instanceof \DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }

    /**
     * A new element written like $parent: with its prefix ("opf:item" in an "opf:manifest"), else without one, so
     * that it is in the default namespace of its place once written. Made with the namespace and no prefix, DOM
     * would take any prefix declared for it nearer (<opf:meta> in a <metadata xmlns:opf="…">).
     *
     * @param array<string, string> $attributes
     */
    private static function newElement(\DOMElement $parent, string $localName, array $attributes): \DOMElement
    {
        $document = $parent->ownerDocument;
        $element = $parent->namespaceURI !== null && $parent->prefix !== null && $parent->prefix !== ''
            ? $document->createElementNS($parent->namespaceURI, $parent->prefix . ':' . $localName)
            : $document->createElement($localName);
        foreach ($attributes as $name => $value) {
            $element->setAttribute($name, $value);
        }

        return $element;
    }

    /**
     * Inserts an element after $after (else after the last element child of $parent), on a line of its own with the
     * indentation of its siblings.
     */
    private static function insertElement(\DOMElement $parent, \DOMElement $element, ?\DOMElement $after = null): void
    {
        $document = $parent->ownerDocument;
        $last = null;
        $indent = null;
        foreach ($parent->childNodes as $node) {
            if ($node instanceof \DOMElement) {
                $last = $node;
                $previous = $node->previousSibling;
                if ($indent === null && $previous instanceof \DOMText && trim($previous->data) === '') {
                    $indent = $previous->data;
                }
            }
        }
        $outer = self::indentOf($parent);
        $indent ??= "\n" . $outer . '  ';
        $after ??= $last;
        if ($after === null) {
            // An empty element: the new one on its own line, the end tag on the next
            foreach (iterator_to_array($parent->childNodes) as $node) {
                if ($node instanceof \DOMText && trim($node->data) === '') {
                    $parent->removeChild($node);
                }
            }
            $parent->appendChild($document->createTextNode($indent));
            $parent->appendChild($element);
            $parent->appendChild($document->createTextNode("\n" . $outer));

            return;
        }
        $next = $after->nextSibling;
        $parent->insertBefore($document->createTextNode($indent), $next);
        $parent->insertBefore($element, $next);
    }

    /**
     * Puts the $localName children of $parent in the order given (moving the existing ones, adding the new ones),
     * each on its own line; the other children stay before them.
     *
     * @param list<\DOMElement> $children
     */
    private static function reorderChildren(\DOMElement $parent, string $localName, array $children): void
    {
        $document = $parent->ownerDocument;
        $outer = self::indentOf($parent);
        $indent = null;
        foreach (iterator_to_array($parent->childNodes) as $node) {
            if ($node instanceof \DOMElement && $node->localName === $localName) {
                $previous = $node->previousSibling;
                if ($previous instanceof \DOMText && trim($previous->data) === '') {
                    $indent ??= $previous->data;
                    $parent->removeChild($previous);
                }
                $parent->removeChild($node);
            }
        }
        // The white space before the end tag goes after the last child again
        $last = $parent->lastChild;
        if ($last instanceof \DOMText && trim($last->data) === '') {
            $parent->removeChild($last);
        }
        $indent ??= "\n" . $outer . '  ';
        foreach ($children as $child) {
            $parent->appendChild($document->createTextNode($indent));
            $parent->appendChild($child);
        }
        $parent->appendChild($document->createTextNode("\n" . $outer));
    }

    /**
     * Removes an element with the white space before it (its line).
     */
    private static function removeElement(\DOMElement $element): void
    {
        $previous = $element->previousSibling;
        if ($previous instanceof \DOMText && trim($previous->data) === '') {
            $previous->parentNode?->removeChild($previous);
        }
        $element->parentNode?->removeChild($element);
    }

    /**
     * The indentation of an element: the white space at the start of its line.
     */
    private static function indentOf(\DOMElement $element): string
    {
        $previous = $element->previousSibling;
        if ($previous instanceof \DOMText && trim($previous->data) === '') {
            $position = strrpos($previous->data, "\n");

            return $position === false ? $previous->data : substr($previous->data, $position + 1);
        }

        return '';
    }
}
