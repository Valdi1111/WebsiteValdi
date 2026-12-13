<?php

namespace App\Tests\BooksBundle\Service\Editor;

use App\BooksBundle\Exception\EditorException;
use App\BooksBundle\Model\Epub\EpubEncryption;
use App\BooksBundle\Model\Epub\EpubWorkingCopy;
use App\BooksBundle\Service\Editor\EpubTreeBuilder;
use App\BooksBundle\Service\Editor\EpubWorkspace;
use App\BooksBundle\Service\Epub\EpubPackageReader;
use App\Tests\BooksBundle\Epub\EpubFixture;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The list of entries of a working copy as files are added, removed and renamed (README §6.1, §6.10): the current
 * list in zip order with each entry's baseline and original name, the removed names, the change count, what one
 * change did (for the open tabs), the names a user may give, and the Book Browser's signs.
 */
class EpubWorkingCopyListTest extends TestCase
{
    private EpubFixture $fixture;
    private EpubWorkspace $workspace;

    protected function setUp(): void
    {
        $this->fixture = new EpubFixture();
        $this->workspace = new EpubWorkspace($this->fixture->path('share'));
    }

    protected function tearDown(): void
    {
        $this->fixture->cleanup();
    }

    public function testAnAddedEntryGoesAtTheEndWithoutBaselineAndIsAChange(): void
    {
        $copy = $this->extract();

        $copy->add('OEBPS/Images/new.png', EpubFixture::PNG);

        $last = $copy->getEntries()[array_key_last($copy->getEntries())];
        $this->assertSame(['name' => 'OEBPS/Images/new.png', 'sha1' => EpubWorkingCopy::ADDED_SHA1, 'size' => EpubWorkingCopy::ADDED_SIZE], $last);
        $this->assertTrue($copy->isAdded('OEBPS/Images/new.png'));
        $this->assertSame(['OEBPS/Images/new.png'], $copy->getModifiedNames());
        $this->assertSame(1, $copy->getChangeCount());
        $this->assertTrue($copy->hasChanges());
        $this->assertTrue($copy->isListChanged());
        $this->assertSame(EpubFixture::PNG, $copy->read('OEBPS/Images/new.png'));
        $this->assertSame(['added' => ['OEBPS/Images/new.png'], 'renamed' => [], 'deleted' => []], $copy->getListChangesHere());
    }

    public function testARemovedEntryLeavesItsNameAndItsFolderIfEmpty(): void
    {
        $copy = $this->extract();

        $copy->remove(EditorBook::FONT);

        $this->assertNull($copy->resolve(EditorBook::FONT));
        $this->assertSame([EditorBook::FONT], $copy->getRemovedNames());
        $this->assertSame(1, $copy->getChangeCount());
        $this->assertFileDoesNotExist($copy->getDir() . '/' . EditorBook::FONT);
        $this->assertDirectoryDoesNotExist($copy->getDir() . '/OEBPS/Fonts', 'a file may take its name later');
        $this->assertDirectoryExists($copy->getDir() . '/OEBPS');
        $this->assertSame(['added' => [], 'renamed' => [], 'deleted' => [EditorBook::FONT]], $copy->getListChangesHere());
    }

    public function testRemovingAnAddedEntryLeavesNothingBehind(): void
    {
        $copy = $this->extract();
        $copy->add('OEBPS/Images/new.png', EpubFixture::PNG);
        $copy = $this->reopen($copy);

        $copy->remove('OEBPS/Images/new.png');

        $this->assertSame([], $copy->getRemovedNames());
        $this->assertFalse($copy->hasChanges());
        $this->assertSame(0, $copy->getChangeCount());
        $this->assertSame(['added' => [], 'renamed' => [], 'deleted' => ['OEBPS/Images/new.png']], $copy->getListChangesHere());
    }

    public function testARenamedEntryKeepsItsPlaceAndItsFirstOriginalName(): void
    {
        $copy = $this->extract();
        $position = array_search(EditorBook::STYLE, array_column($copy->getEntries(), 'name'), true);

        $copy->rename(EditorBook::STYLE, 'OEBPS/css/main.css');
        $copy->rename('OEBPS/css/main.css', 'OEBPS/css/other.css');

        $entry = $copy->getEntries()[$position];
        $this->assertSame('OEBPS/css/other.css', $entry['name']);
        $this->assertSame(EditorBook::STYLE, $entry['original']);
        $this->assertSame([EditorBook::STYLE => 'OEBPS/css/other.css'], $copy->getRenames());
        $this->assertSame([], $copy->getModifiedNames(), 'the content is the same');
        $this->assertSame(['OEBPS/css/other.css'], $copy->getChangedNames());
        $this->assertSame(1, $copy->getChangeCount());
        $this->assertDirectoryDoesNotExist($copy->getDir() . '/OEBPS/Styles');
        $this->assertSame("p { margin: 0; }\n", $copy->read('OEBPS/css/other.css'));
        $this->assertSame(['added' => [], 'renamed' => [['from' => EditorBook::STYLE, 'to' => 'OEBPS/css/other.css']], 'deleted' => []], $copy->getListChangesHere());
    }

    public function testRenamedBackToItsOriginalNameItIsNoChange(): void
    {
        $copy = $this->extract();
        $copy->rename(EditorBook::STYLE, 'OEBPS/css/main.css');
        $copy = $this->reopen($copy);

        $copy->rename('OEBPS/css/main.css', EditorBook::STYLE);

        $this->assertArrayNotHasKey('original', $copy->getEntries()[array_search(EditorBook::STYLE, array_column($copy->getEntries(), 'name'), true)]);
        $this->assertFalse($copy->hasChanges());
        $this->assertSame([], $copy->getRenames());
    }

    public function testRemovingARenamedEntryRemovesItsOriginalName(): void
    {
        $copy = $this->extract();
        $copy->rename(EditorBook::STYLE, 'OEBPS/css/main.css');
        $copy = $this->reopen($copy);

        $copy->remove('OEBPS/css/main.css');

        $this->assertSame([EditorBook::STYLE], $copy->getRemovedNames());
        $this->assertSame(['added' => [], 'renamed' => [], 'deleted' => ['OEBPS/css/main.css']], $copy->getListChangesHere(), 'the name the page knows');
    }

    public function testANameTakenByAnotherFileStaysRemoved(): void
    {
        $copy = $this->extract();
        $copy->remove(EditorBook::EXTRA);
        $copy->add(EditorBook::EXTRA, 'another file');

        $this->assertSame([EditorBook::EXTRA], $copy->getRemovedNames());
        $this->assertTrue($copy->isAdded(EditorBook::EXTRA));
        $this->assertSame(2, $copy->getChangeCount(), 'the old file deleted, a new one added');

        // Deleted again: the .epub still has the old file, so there is still something to save
        $copy->remove(EditorBook::EXTRA);
        $this->assertSame([EditorBook::EXTRA], $copy->getRemovedNames());
        $this->assertTrue($copy->hasChanges());

        // Another file renamed to a deleted name, then deleted: both names are removed
        $copy->remove(EditorBook::CHAPTER_3);
        $copy->rename(EditorBook::STYLE, EditorBook::CHAPTER_3);
        $copy->remove(EditorBook::CHAPTER_3);
        $this->assertSame([EditorBook::EXTRA, EditorBook::CHAPTER_3, EditorBook::STYLE], $copy->getRemovedNames());
    }

    public function testAnAddedEntryRenamedStaysAddedWithoutOriginalName(): void
    {
        $copy = $this->extract();
        $copy->add('OEBPS/new.css', 'p {}');

        $copy->rename('OEBPS/new.css', 'OEBPS/Styles/new.css');

        $this->assertTrue($copy->isAdded('OEBPS/Styles/new.css'));
        $this->assertNull($copy->getOriginalName('OEBPS/Styles/new.css'));
        $this->assertSame(['added' => ['OEBPS/Styles/new.css'], 'renamed' => [], 'deleted' => []], $copy->getListChangesHere());
    }

    public function testTheWrittenNamesFollowARename(): void
    {
        $copy = $this->extract();
        $copy->write(EditorBook::CHAPTER_1, '<html/>');
        $copy->write(EditorBook::STYLE, 'p {}');

        $copy->rename(EditorBook::CHAPTER_1, 'OEBPS/Text/one.xhtml');

        $this->assertSame(['OEBPS/Text/one.xhtml', EditorBook::STYLE], $copy->getWrittenNames());
        $copy->remove(EditorBook::STYLE);
        $this->assertSame(['OEBPS/Text/one.xhtml'], $copy->getWrittenNames());
    }

    public function testTheSnapshotHasTheCurrentNamesWithoutOriginal(): void
    {
        $copy = $this->extract();
        $copy->rename(EditorBook::STYLE, 'OEBPS/css/main.css');
        $copy->add('OEBPS/new.css', 'p {}');

        $snapshot = $copy->snapshot();

        $byName = array_column($snapshot, null, 'name');
        $this->assertSame(['name' => 'OEBPS/css/main.css', 'sha1' => sha1("p { margin: 0; }\n"), 'size' => 17], $byName['OEBPS/css/main.css']);
        $this->assertSame(['name' => 'OEBPS/new.css', 'sha1' => sha1('p {}'), 'size' => 4], $byName['OEBPS/new.css']);
        $this->assertSame('OEBPS/new.css', $snapshot[array_key_last($snapshot)]['name']);
    }

    public function testAnUntouchedListIsNotChanged(): void
    {
        $copy = $this->extract();
        $copy->write(EditorBook::STYLE, 'p {}');

        $this->assertFalse($copy->isListChanged());
        $this->assertSame(['added' => [], 'renamed' => [], 'deleted' => []], $copy->getListChangesHere());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function refusedNames(): iterable
    {
        yield 'empty' => ['', 'cannot be empty'];
        yield 'parent folder' => ['OEBPS/../evil.css', 'not a valid path'];
        yield 'absolute' => ['/evil.css', 'not a valid path'];
        yield 'backslash' => ['OEBPS\\evil.css', 'not a valid path'];
        yield 'empty segment' => ['OEBPS//evil.css', 'not a valid path'];
        yield 'too long' => ['OEBPS/' . str_repeat('a', 256) . '.css', 'longer than 255'];
        yield 'forbidden character' => ['OEBPS/what?.css', 'cannot have control characters'];
        yield 'colon' => ['OEBPS/a:b.css', 'cannot have control characters'];
        yield 'control character' => ["OEBPS/a\tb.css", 'cannot have control characters'];
        yield 'C1 control character' => ["OEBPS/a\u{0085}b.css", 'cannot have control characters'];
        yield 'ending with a dot' => ['OEBPS/Text./a.css', 'cannot end with "."'];
        yield 'mimetype' => ['mimetype', 'container'];
        yield 'META-INF' => ['META-INF/other.xml', 'container'];
        yield 'META-INF in another case' => ['meta-inf/other.xml', 'container'];
        yield 'an existing file' => [EditorBook::STYLE, 'already has a file'];
        yield 'an existing file in another case' => ['OEBPS/styles/STYLE.css', 'could not tell the two apart'];
        yield 'an existing file in another Unicode form' => ["OEBPS/Text/Chapter u\u{0308} 3.xhtml", 'already has'];
        yield 'a folder' => ['OEBPS/Text', 'both a file and a folder'];
        yield 'inside a file' => [EditorBook::STYLE . '/inside.css', 'both a file and a folder'];
        yield 'a folder in another case' => ['OEBPS/text', 'both a file and a folder'];
        yield 'inside a file in another case' => ['OEBPS/Images/COVER.PNG/x.png', 'both a file and a folder'];
    }

    #[DataProvider('refusedNames')]
    public function testANewNameIsCheckedLikeTheExtraction(string $name, string $reason): void
    {
        $copy = $this->extract();

        try {
            $copy->checkNewName($name);
            $this->fail(sprintf('"%s" was accepted.', $name));
        } catch (EditorException $e) {
            $this->assertStringContainsString($reason, $e->getMessage());
        }
    }

    public function testANewNameIsGivenInNfcAndAFileMayChangeTheCaseOfItsOwnName(): void
    {
        $copy = $this->extract();

        $this->assertSame("OEBPS/Text/\u{00FC}ber.xhtml", $copy->checkNewName("OEBPS/Text/u\u{0308}ber.xhtml"));
        $this->assertSame('OEBPS/Styles/Style.css', $copy->checkNewName('OEBPS/Styles/Style.css', EditorBook::STYLE));
        $this->assertSame('OEBPS/Text/a & b (1).xhtml', $copy->checkNewName(' OEBPS/Text/a & b (1).xhtml '));
        // Letters beyond ASCII are no control characters (the C1 range is code points, not UTF-8 bytes)
        $this->assertSame('OEBPS/Text/École 第一章.xhtml', $copy->checkNewName('OEBPS/Text/École 第一章.xhtml'));
        // A new folder in another letter case than an existing one is one folder on a case-insensitive file
        // system: harmless, the files in it keep names of their own
        $this->assertSame('oebps/Text/new.xhtml', $copy->checkNewName('oebps/Text/new.xhtml'));
    }

    public function testARenamedFileCannotBecomeAFolderOfItsNewNameNorTakeTheNameOfItsFolder(): void
    {
        $copy = $this->extract();
        $copy->add('OEBPS/d.xhtml/c.xhtml', '<html/>');

        foreach ([
            [EditorBook::CHAPTER_1, EditorBook::CHAPTER_1 . '/x.xhtml', EditorBook::CHAPTER_1],
            [EditorBook::CHAPTER_1, 'OEBPS/Text/CHAPTER1.XHTML/x.xhtml', EditorBook::CHAPTER_1],
            ['OEBPS/d.xhtml/c.xhtml', 'OEBPS/d.xhtml', 'OEBPS/d.xhtml'],
            ['OEBPS/d.xhtml/c.xhtml', 'OEBPS/D.xhtml', 'OEBPS/D.xhtml'],
        ] as [$from, $to, $clash]) {
            try {
                $copy->checkNewName($to, $from);
                $this->fail(sprintf('"%s" was accepted for "%s".', $to, $from));
            } catch (EditorException $e) {
                $this->assertSame(sprintf('"%s" would be both a file and a folder.', $clash), $e->getMessage());
            }
        }
        $this->assertSame('OEBPS/Text/chapter1/x.xhtml', $copy->checkNewName('OEBPS/Text/chapter1/x.xhtml', EditorBook::CHAPTER_1));
    }

    public function testTheDiskIsCheckedBeforeARename(): void
    {
        $copy = $this->extract();
        // What the list does not show: a folder and a file left in the working copy's folder
        mkdir($copy->getDir() . '/OEBPS/Text/stray.xhtml');
        file_put_contents($copy->getDir() . '/OEBPS/Stray', 'x');

        foreach ([
            'OEBPS/Text/stray.xhtml' => 'is already in the folder of the working copy',
            'OEBPS/Stray/a.xhtml' => '"OEBPS/Stray" is a file',
        ] as $to => $reason) {
            $this->assertSame($to, $copy->checkNewName($to, EditorBook::CHAPTER_1), 'the list has no such name');
            try {
                $copy->checkRenameOnDisk(EditorBook::CHAPTER_1, $to);
                $this->fail(sprintf('"%s" was accepted.', $to));
            } catch (EditorException $e) {
                $this->assertStringContainsString($reason, $e->getMessage());
            }
        }
        $copy->checkRenameOnDisk(EditorBook::CHAPTER_1, 'OEBPS/Text/Chapter1.xhtml');
        $copy->checkRenameOnDisk(EditorBook::CHAPTER_1, 'OEBPS/New/chapter1.xhtml');
        $this->assertFileExists($copy->getDir() . '/' . EditorBook::CHAPTER_1, 'nothing changed');
        $this->assertDirectoryDoesNotExist($copy->getDir() . '/OEBPS/New');
    }

    public function testTheBookBrowserShowsAddedRenamedAndChangedFilesWithTheirSize(): void
    {
        $copy = $this->extract();
        $copy->add('OEBPS/Images/new.png', EpubFixture::PNG);
        $copy->rename(EditorBook::STYLE, 'OEBPS/css/main.css');
        $copy->write(EditorBook::CHAPTER_1, '<html/>');
        $package = (new EpubPackageReader())->read($copy);

        $files = array_column((new EpubTreeBuilder())->build($copy, $package, EpubEncryption::none(), $copy->getModifiedNames()), null, 'path');

        $this->assertTrue($files['OEBPS/Images/new.png']['added']);
        $this->assertTrue($files['OEBPS/Images/new.png']['modified']);
        $this->assertSame(strlen(EpubFixture::PNG), $files['OEBPS/Images/new.png']['size'], 'not the -1 of the list');
        $this->assertFalse($files['OEBPS/Images/new.png']['in_manifest']);
        $this->assertSame(EditorBook::STYLE, $files['OEBPS/css/main.css']['original']);
        $this->assertTrue($files['OEBPS/css/main.css']['modified']);
        $this->assertFalse($files['OEBPS/css/main.css']['added']);
        $this->assertSame(7, $files[EditorBook::CHAPTER_1]['size']);
        $this->assertTrue($files[EditorBook::CHAPTER_1]['modified']);
        $this->assertNull($files[EditorBook::CHAPTER_1]['original']);
        $this->assertFalse($files[EditorBook::CHAPTER_2]['modified']);
        $this->assertTrue($files[EditorBook::NAV]['nav']);
        $this->assertFalse($files[EditorBook::CHAPTER_2]['nav']);
        $this->assertTrue($files[EditorBook::COVER]['cover']);
        $this->assertFalse($files['OEBPS/Images/new.png']['cover']);
    }

    public function testTheDefaultFoldersAreTheBooksOwn(): void
    {
        $copy = $this->extract();
        $package = (new EpubPackageReader())->read($copy);
        $files = (new EpubTreeBuilder())->build($copy, $package, EpubEncryption::none(), []);

        $folders = EpubTreeBuilder::defaultFolders($files, $package);

        $this->assertSame('OEBPS/Text', $folders['text']);
        $this->assertSame('OEBPS/Styles', $folders['styles']);
        $this->assertSame('OEBPS/Images', $folders['images']);
        $this->assertSame('OEBPS/Fonts', $folders['fonts']);
        $this->assertSame('OEBPS/Audio', $folders['audio'], 'none in the book: next to the package document');
        $this->assertSame('images', EpubTreeBuilder::groupOfName('a.WEBP'));
        $this->assertSame('text', EpubTreeBuilder::groupOfName('a.xhtml'));
    }

    private function extract(): EpubWorkingCopy
    {
        return $this->workspace->extract(EditorBook::create($this->fixture), 9);
    }

    /**
     * The same working copy as a new request sees it: from the list the session stored.
     */
    private function reopen(EpubWorkingCopy $copy): EpubWorkingCopy
    {
        return $this->workspace->open(9, $copy->getEntries(), $copy->getRemovedNames());
    }
}
