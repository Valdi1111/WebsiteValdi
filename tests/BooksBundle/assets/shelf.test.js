import assert from "node:assert/strict";
import { test } from "node:test";
import {
    chosenSeries, compareVolumes, mainAction, metadataAtTop, newVolumesLabel, ownedOf, ranobeDbId, searchOfSection, seriesInShelf, titleInShelf,
} from "../../../src/BooksBundle/assets/utils/shelf.js";

const book = (id, number, fraction = null, changes = {}) => ({
    id, url: `/Saga/Saga ${number}.epub`, missing: false,
    book_metadata: { title: `Saga, Vol. ${number}`, series_index: `${number}.00` },
    book_progress: fraction === null ? null : { fraction }, ...changes,
});
const shelf = (changes = {}) => ({ name: 'Saga', continue: null, last_read: null, main_series: null, ...changes });
const LAST_READ = '2026-12-30T10:00:00+00:00';

test("the volumes go by their number, or by file name when one has none", () => {
    const ids = books => books.sort(compareVolumes).map(({ id }) => id);
    assert.deepEqual(ids([book(10, 10), book(2, 2, null, { url: '/Saga/Z.epub' })]), [2, 10]);
    assert.deepEqual(ids([{ id: 10, url: '/Saga/LN 10.epub' }, { id: 2, url: '/Saga/LN 2.epub' }]), [2, 10]);
});

test("the button of the new volumes counts the skipped ones too", () => {
    assert.deepEqual([[3, 0], [3, 1], [0, 1], [0, 0]].map(counts => newVolumesLabel(...counts)), ['3 new', '3 new, 1 skipped', '1 skipped', null]);
});

test("the button goes on with the book of the server, and says how far it is", () => {
    const next = { book_id: 3, title: 'Saga, Vol. 3', fraction: 0.456 };
    const groups = [{ books: [book(1, 1), book(3, 3)] }];
    assert.deepEqual(mainAction(shelf({ continue: next, last_read: LAST_READ }), groups), { bookId: 3, label: 'Continue', note: 'Vol. 3, 45%' });
    assert.equal(mainAction(shelf({ continue: { ...next, fraction: 0 }, last_read: LAST_READ }), groups).note, 'Vol. 3');
});

test("the title of a book is without the name of its shelf, which would push the number out of a phone", () => {
    const cases = [
        ['Saga', 'Saga, Vol. 12: Mist', 'Vol. 12: Mist'],
        ['Saga', 'Saga Volume 3', 'Volume 3'],
        ['Saga', 'Saga (Light Novel) Vol. 3', '(Light Novel) Vol. 3'],
        ["World's End: The Long Road!", 'World’s End: The Long Road!, Vol. 1', 'Vol. 1'],
        ["World's End: The Long Road!", 'World’s End: Part 4 The Founder Volume 9', 'Part 4 The Founder Volume 9'],
        ['Saga - The North', 'SAGA—The North - Volume 01', 'Volume 01'],
        ['Saga', 'Saga Side Story: Year One, Vol. 1', 'Saga Side Story: Year One, Vol. 1'],
        ['Saga', 'Sagas, Vol. 1', 'Sagas, Vol. 1'],
        ['Saga', 'Saga', 'Saga'],
        ['Saga', 'Saga: ', 'Saga: '],
        ['Saga: The North', 'Saga: The North', 'Saga: The North'],
        ['Saga: The North', 'Saga: The North Fan Book', 'Saga: The North Fan Book'],
        ['Re:Saga', 'Re:Saga -The Long Road-, Vol. 1', 'Re:Saga -The Long Road-, Vol. 1'],
        ['Re:Saga', 'Re:Saga, Vol. 1', 'Vol. 1'],
        ['物語', '物語: 第一巻', '第一巻'],
        ['!!!', 'Vol. 1', 'Vol. 1'],
    ];
    cases.forEach(([name, title, expected]) => assert.equal(titleInShelf(title, name), expected, `${title} in ${name}`));
    // In a sub-folder with a series of its own
    assert.equal(titleInShelf('Saga Side Story: Year One, Vol. 1', 'Saga', 'Saga Side Story: Year One'), 'Vol. 1');
    assert.equal(titleInShelf('Saga: Official Fanbook Volume 1', 'Saga', 'Saga: Fanbook'), 'Official Fanbook Volume 1');
});

test("a shelf that was never read starts from the first volume with its file, in whatever order the page has them", () => {
    const books = [book(3, 3), book(2, 2), book(1, 1, null, { missing: true })];
    assert.deepEqual(mainAction(shelf(), [{ books }]), { bookId: 2, label: 'Start reading', note: 'Vol. 2' });
    assert.deepEqual(books.map(({ id }) => id), [3, 2, 1], "The order of the page stays");
});

test("volumes marked as read without being opened are not offered again", () => {
    const action = mainAction(shelf(), [{ books: [book(1, 1, 1), book(2, 2, 1), book(3, 3)] }]);
    assert.deepEqual(action, { bookId: 3, label: 'Start reading', note: 'Vol. 3' });
});

test("after the last volume it goes on with the sub-folder that has something left", () => {
    const groups = [{ books: [book(1, 1, 1), book(2, 2, 1)] }, { books: [book(7, 1)] }];
    assert.deepEqual(mainAction(shelf({ last_read: LAST_READ }), groups), { bookId: 7, label: 'Continue', note: 'Vol. 1' });
});

test("the main series comes first, by volume, in whatever folder its books are", () => {
    const groups = [{ books: [book(9, 1)] }, { books: [book(1, 1, 1), book(3, 3)] }, { books: [book(2, 2)] }];
    const main = { owned: 3, total: 3, book_ids: [1, 2, 3] };
    assert.equal(mainAction(shelf({ main_series: main }), groups).bookId, 2);
    assert.equal(mainAction(shelf({ main_series: { ...main, book_ids: [1] } }), groups).bookId, 9, "Then what is left of the others");
    assert.equal(mainAction(shelf({ main_series: main }), [{ books: [book(9, 1, 1)] }, { books: [book(2, 2, 1), book(1, 1, 1)] }]).bookId, 1, "Read again");
});

test("a shelf that is all read starts again, and one without files has no button", () => {
    const untitled = book(1, 1, 1, { book_metadata: null });
    assert.deepEqual(mainAction(shelf({ last_read: LAST_READ }), [{ books: [untitled] }]), { bookId: 1, label: 'Read again', note: 'Saga 1.epub' });
    assert.equal(mainAction(shelf(), [{ books: [book(1, 1, null, { missing: true })] }]), null);
    assert.equal(mainAction(shelf(), []), null);
});

test("the number of a series is in its address on RanobeDB", () => {
    assert.equal(ranobeDbId(' https://ranobedb.org/series/4602 '), 4602);
    assert.equal(ranobeDbId('ranobedb.org/series/4602?tab=books'), 4602);
    ['Saga', '86', 'https://ranobedb.org/book/4602', 'https://ranobedb.org/series/46a'].forEach(text => assert.equal(ranobeDbId(text), null, text));
});

test("how many volumes are there is said of a series that has any", () => {
    assert.deepEqual(ownedOf({ owned: 6, total: 12 }), { have: 6, total: 12, noun: 'volumes' });
    [{ owned: 0, total: 12 }, { owned: null, total: null }, null].forEach(series => assert.equal(ownedOf(series), null));
});

test("the top of the page has the description when books are right in the folder of the shelf", () => {
    const metadata = { description: 'A text.', rating: 80, year: 2020, status: 'releasing', authors: ['Aki Author'], locked: [] };
    const [root, part] = [{ part: null }, { part: {} }];
    [[root, part], [root], [part], []].forEach(groups => assert.equal(metadataAtTop({ metadata }, groups), metadata));
    assert.equal(metadataAtTop({ metadata: null }, [part, part]), null);

    const bare = { ...metadata, description: null, rating: null, year: null };
    assert.deepEqual(metadataAtTop({ metadata }, [part, part]), bare);
    const locked = ['description', 'year'];
    assert.deepEqual(metadataAtTop({ metadata: { ...metadata, locked } }, [part, part]), { ...bare, description: 'A text.', locked }, "What an admin wrote stays");
});

test("a section names its series when the folder does not", () => {
    const main = { name: 'Saga', ranobedb_id: 677 };
    const cases = [
        ['Side Story I', { id: 9, title: 'Saga: Side Story: Year One' }, 'Side Story: Year One'],
        ['Side Story', { id: 9, title: 'Another Story' }, 'Another Story'],
        ['side story - year one', { id: 9, title: 'Saga: Side Story: Year One' }, null],
        ['Saga - Prequel', { id: 9, title: 'Saga: Prequel' }, null],
        ['Part 2', { id: 677, title: 'Saga' }, null],
        ['Others', null, null],
    ];
    cases.forEach(([name, ranobedb, expected]) => assert.equal(seriesInShelf({ name, part: { ranobedb } }, main), expected, name));
});

test("only a series that an admin chose is saved for a section", () => {
    assert.equal(chosenSeries({ ranobedb_id: 9, ranobedb_manual: false }, ['original_url']), null, "The titles of its books say it");
    assert.equal(chosenSeries({ ranobedb_id: 9, ranobedb_manual: true }, ['original_url']), 9);
    assert.equal(chosenSeries({ ranobedb_id: 10, ranobedb_manual: false }, ['ranobedb_id']), 10, "A number written by hand");
    assert.equal(chosenSeries({ ranobedb_id: null, ranobedb_manual: true }, ['ranobedb_id']), null, "Emptied");
});

test("a section is looked for with its own series, or as a part of the saga", () => {
    const saga = { name: 'Saga: The Long Road', ranobedb_id: 1 };
    const search = (name, ranobedb) => searchOfSection({ name, part: { ranobedb } }, saga);
    assert.equal(search('Side Story I', { id: 2, title: 'Saga Side Story: Year One' }), 'Saga Side Story: Year One');
    assert.equal(search('Part 2', { id: 1, title: 'Saga: The Long Road' }), 'Saga Part 2');
    assert.equal(search('Fanbook', null), 'Saga Fanbook');
});
