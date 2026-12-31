import assert from "node:assert/strict";
import { test } from "node:test";
import { compareVolumes, mainAction, ownedOf, ranobeDbId, titleInShelf } from "../../../src/BooksBundle/assets/utils/shelf.js";

const book = (id, number, fraction = null, changes = {}) => ({
    id, url: `/Saga/Saga ${number}.epub`, missing: false,
    book_metadata: { title: `Saga, Vol. ${number}`, series_index: `${number}.00` },
    book_progress: fraction === null ? null : { fraction }, ...changes,
});
const shelf = (changes = {}) => ({ name: 'Saga', continue: null, last_read: null, ...changes });
const LAST_READ = '2026-12-30T10:00:00+00:00';

test("the volumes go by their number, or by file name when one has none", () => {
    const ids = books => books.sort(compareVolumes).map(({ id }) => id);
    assert.deepEqual(ids([book(10, 10), book(2, 2, null, { url: '/Saga/Z.epub' })]), [2, 10]);
    assert.deepEqual(ids([{ id: 10, url: '/Saga/LN 10.epub' }, { id: 2, url: '/Saga/LN 2.epub' }]), [2, 10]);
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

test("how many volumes are there is said only when the total is known and not behind", () => {
    assert.deepEqual(ownedOf({ volumes_count: 6, metadata: { total_volumes: 12 } }), { have: 6, total: 12, noun: 'volumes' });
    assert.equal(ownedOf({ volumes_count: 13, metadata: { total_volumes: 12 } }), null);
    assert.equal(ownedOf({ volumes_count: 6, metadata: { total_volumes: null } }), null);
    assert.equal(ownedOf({ volumes_count: 6, metadata: null }), null);
    assert.equal(ownedOf({ volumes_count: 0, metadata: { total_volumes: 12 } }), null);
});
