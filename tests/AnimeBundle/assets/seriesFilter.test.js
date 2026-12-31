import assert from "node:assert/strict";
import { test } from "node:test";
import {
    needsAttention, NOTES_FILTER, seriesMatches, UNOWNED_FILES_FILTER,
} from "../../../src/AnimeBundle/assets/components/library-check/seriesFilter.js";

const FILES = { type: "unowned_files", folder: "/Show/Stagione 1", count: 3, names: [] };
const NUMBERS = { type: "episode_numbers", offset: 12 };
const all = [
    { title: "Moved", classes: ["moved"], notes: [] },
    { title: "Moved with files", classes: ["moved"], notes: [FILES] },
    { title: "Only files", classes: [], notes: [FILES], season_folder: { folder: "/Show/Stagione 1" } },
    { title: "Numbers", classes: [], notes: [FILES, NUMBERS] },
];
const listed = (filter, search = "") => all.filter(series => seriesMatches(series, filter, search)).map(series => series.title);

test("a series whose only news is files without a record is not listed by default", () => {
    assert.deepEqual(listed([]), ["Moved", "Moved with files", "Numbers"]);
    assert.deepEqual(all.filter(needsAttention).map(series => series.title), listed([]));
});

test("a search alone does not bring the hidden series back", () => {
    assert.deepEqual(listed([], "stagione 1"), []);
    assert.deepEqual(listed([UNOWNED_FILES_FILTER], "stagione 1"), ["Only files"]);
});

test("the filters add up, and the files without a record are not the other notes", () => {
    assert.deepEqual(listed([UNOWNED_FILES_FILTER]), ["Moved with files", "Only files", "Numbers"]);
    assert.deepEqual(listed([NOTES_FILTER]), ["Numbers"]);
    assert.deepEqual(listed(["moved", NOTES_FILTER]), ["Moved", "Moved with files", "Numbers"]);
    assert.deepEqual(listed(["duplicate"]), []);
});
