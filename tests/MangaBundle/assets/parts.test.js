import assert from "node:assert/strict";
import { test } from "node:test";
import { isNotice, nounOf, ownedOf, readingState, relinkTargets } from "../../../src/MangaBundle/assets/utils/parts.js";

const part = (id, number, changes = {}) => ({
    id, number, kind: 'chapter', state: 'present', error: null, counted: true, page_count: 40, progress: null, ...changes,
});
const ids = parts => parts.map(({ id }) => id);

test("the noun is the kind only when every part has it", () => {
    assert.equal(nounOf([part(1, 1), part(2, 2)]), 'chapter');
    assert.equal(nounOf([part(1, 1), part(2, 2, { kind: 'volume' })]), 'part');
    assert.equal(nounOf([]), 'part');
});

test("a notice has a decimal number and at most 5 pages", () => {
    assert.equal(isNotice(part(1, 10.5, { page_count: 5 })), true);
    assert.equal(isNotice(part(1, 10.5, { page_count: 6 })), false);
    assert.equal(isNotice(part(1, 10, { page_count: 1 })), false);
    assert.equal(isNotice(part(1, null, { page_count: 1 })), false);
});

test("a part left out of the count is not a notice: an admin already chose what to do with it", () => {
    assert.equal(isNotice(part(1, 10.5, { page_count: 5, counted: false })), false);
});

test("a part that is gone or cannot be read is not a notice", () => {
    assert.equal(isNotice(part(1, 10.5, { page_count: 1, state: 'missing' })), false);
    assert.equal(isNotice(part(1, 10.5, { page_count: 0, error: 'RAR' })), false);
});

test("the parts with the same number and kind come first, the others keep their order", () => {
    const missing = part(9, 2, { state: 'missing' });
    const parts = [part(1, 1), part(2, 2, { kind: 'volume' }), part(3, 3), part(4, 2), missing, part(5, 4, { state: 'missing' })];
    assert.deepEqual(ids(relinkTargets(missing, parts)), [4, 2, 1, 3]);
});

test("without a number no part comes first", () => {
    const missing = part(9, null, { state: 'missing' });
    assert.deepEqual(ids(relinkTargets(missing, [part(1, 1), part(2, null), missing])), [1, 2]);
});

const series = (volumes, chapters, totalVolumes, totalChapters) => ({
    volumes_count: volumes, chapters_count: chapters, total_volumes: totalVolumes, total_chapters: totalChapters,
});

test("what is in the library is compared with the total of the same kind", () => {
    assert.deepEqual(ownedOf(series(0, 40, 14, 201)), { have: 40, total: 201, noun: 'chapters' });
    assert.deepEqual(ownedOf(series(3, 0, 15, 147)), { have: 3, total: 15, noun: 'volumes' });
});

test("nothing is compared when it would be wrong", () => {
    assert.equal(ownedOf(series(0, 40, null, null)), null);
    assert.equal(ownedOf(series(2, 40, 15, 147)), null);
    assert.equal(ownedOf(series(0, 205, null, 201)), null);
    assert.equal(ownedOf(series(0, 0, 15, 147)), null);
});

test("the state says first what is wrong with the file", () => {
    const progress = { page: 8, finished: false };
    assert.deepEqual(readingState(part(1, 1)), { text: '', problem: false });
    assert.deepEqual(readingState(part(1, 1, { progress })), { text: 'Page 8 / 40', problem: false });
    assert.deepEqual(readingState(part(1, 1, { progress: { page: 40, finished: true } })), { text: 'Read', problem: false });
    assert.deepEqual(readingState(part(1, 1, { progress, error: 'RAR' })), { text: 'Cannot be read', problem: true });
    assert.deepEqual(readingState(part(1, 1, { progress, error: 'RAR', state: 'missing' })), { text: 'Not on the disk', problem: true });
});
