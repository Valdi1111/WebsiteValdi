import assert from "node:assert/strict";
import { test } from "node:test";
import { describeFiles, describeRemoval } from "../../../src/MangaBundle/assets/utils/removal.js";

const removal = { series: 0, parts: 1, missing: 0, size: 0, users: 0 };

test("it says how many, how large and whose progress is lost", () => {
    assert.deepEqual(describeRemoval({ series: 2, parts: 40, missing: 0, size: 3 * 1024 ** 3, users: 1 }, true), [
        '2 series with 40 parts, 3 GB on the disk.',
        '1 user has a progress there, which is lost for good.',
    ]);
});

test("it says what is already gone from the disk", () => {
    assert.deepEqual(describeRemoval({ ...removal, parts: 3, missing: 1, size: 1024 }, true), [
        '3 parts, 1 KB on the disk.',
        '1 part is not on the disk any more.',
    ]);
    assert.deepEqual(describeRemoval({ ...removal, missing: 1 }, false), [
        '1 part.',
        'Nothing of it is on the disk any more.',
    ]);
});

test("a series without parts is still on the disk", () => {
    assert.deepEqual(describeRemoval({ ...removal, series: 1, parts: 0 }, true), ['1 series, 0 B on the disk.']);
});

test("the whole folder of a series goes, with what the site does not list", () => {
    assert.equal(describeFiles({ series: 0, other_files: 0 }), 'The files are deleted for good: this cannot be undone.');
    assert.equal(describeFiles({ series: 1, other_files: 0 }), 'The whole folder goes: this cannot be undone.');
    assert.equal(describeFiles({ series: 1, other_files: 3 }), 'The whole folder goes, with 3 other files in it: this cannot be undone.');
    assert.equal(describeFiles({ series: 2, other_files: 1 }), 'The whole folders go, with 1 other file in them: this cannot be undone.');
});
