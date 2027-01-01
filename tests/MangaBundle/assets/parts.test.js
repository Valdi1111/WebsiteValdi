import assert from "node:assert/strict";
import { test } from "node:test";
import { doublesOf, isNotice, nounOf, ownedOf, readingState, relinkTargets, withFullNames } from "../../../src/MangaBundle/assets/utils/parts.js";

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

/** As the server names a file: without its extension */
const file = (id, path, changes = {}) => {
    const [, folder = '', base] = /^(?:(.*)\/)?(.*)$/.exec(path);
    return part(id, null, { path, folder, name: base.replace(/\.(cbz|zip|cbr)$/, ''), ...changes });
};
const doubles = (...files) => doublesOf(files).map(ids);

test("a folder and an archive of the same chapter are doubled, whatever pages they have", () => {
    assert.deepEqual(doubles(
        file(1, 'Chapter 11.cbz'), file(2, 'Chapter 12', { page_count: 7 }), file(3, 'Chapter 12.cbz'), file(4, 'Chapter 13.cbz'),
    ), [[2, 3]]);
});

test("the group that translated a chapter does not make it another one", () => {
    assert.deepEqual(doubles(file(1, 'Chapter 12.cbz'), file(2, 'Chapter 12 [Tapas].cbz'), file(3, 'chapter 12 [Valir Scans].zip')), [[1, 2, 3]]);
    assert.deepEqual(doubles(file(1, 'Chapter 90 [END].cbz'), file(2, 'Chapter 90 [END] [Tapas].cbz')), [[1, 2]]);
});

test("another number, another season and another folder are other chapters", () => {
    assert.deepEqual(doubles(
        file(1, 'Chapter 12.cbz'), file(2, 'Chapter 12.1.cbz'), file(3, 'Chapter 12.10.cbz'), file(4, 'Chapter 12a.cbz'),
        file(5, 'Chapter 12 [Season 2].cbz'), file(6, 'Extra/Chapter 12.cbz'),
    ), []);
});

test("a name that is only a group is the whole name", () => {
    assert.deepEqual(doubles(file(1, '[Extra].cbz'), file(2, '[Notice].cbz')), []);
});

test("a file that is gone, or that an admin left out of the count, is not a double", () => {
    assert.deepEqual(doubles(file(1, 'Chapter 12.cbz'), file(2, 'Chapter 12 [Tapas].cbz', { state: 'missing' })), []);
    assert.deepEqual(doubles(file(1, 'Chapter 12.cbz'), file(2, 'Chapter 12 [Tapas].cbz', { counted: false })), []);
});

test("the full name has the file only when another part of the series has the same label", () => {
    const names = withFullNames([
        file(1, 'Chapter 12.cbz', { label: 'Chapter 12' }),
        file(2, 'Chapter 12 [Group].cbz', { label: 'Chapter 12' }),
        file(3, 'Season 1/Chapter 1.cbz', { label: 'Chapter 1' }),
        file(4, 'Season 2/Chapter 1.cbz', { label: 'Chapter 1' }),
        file(5, 'Chapter 13.cbz', { label: 'Chapter 13' }),
    ]).map(({ full_name: name }) => name);

    assert.deepEqual(names, [
        'Chapter 12 (Chapter 12.cbz)',
        'Chapter 12 (Chapter 12 [Group].cbz)',
        'Chapter 1 (Season 1/Chapter 1.cbz)',
        'Chapter 1 (Season 2/Chapter 1.cbz)',
        'Chapter 13',
    ]);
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
