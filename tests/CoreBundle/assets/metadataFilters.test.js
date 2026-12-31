import assert from "node:assert/strict";
import { test } from "node:test";
import {
    filterFields, filterTags, matchesFilters, readFilters, SERIES_FILTERS, SHELF_FILTERS, splitNames, valuesOf,
} from "../../../src/CoreBundle/assets/components/metadata/metadataFilters.js";

const read = (query, names = SERIES_FILTERS) => readFilters(names, new URLSearchParams(query));
const shelf = (changes = {}) => ({
    authors: ['Aki "The Pen" Author'], genres: ['Comedy', 'Slice of Life', '100%'], status: 'releasing', content_rating: 'safe', licensed: true, ...changes,
});
const NONE = { genre: '', author: '', series_status: '', content_rating: '', licensed: '', type: '' };
const NOTHING = { authors: [], genres: [], status: null, content_rating: null, licensed: null };

test("the filters of an address, without the values that the server refuses", () => {
    assert.deepEqual(
        read('genre=Comedy,Drama&author=Zo%C3%AB&series_status=hiatus&content_rating=safe&licensed=false&type=manhwa&status=read'),
        { genre: 'Comedy,Drama', author: 'Zoë', series_status: 'hiatus', content_rating: 'safe', licensed: 'false', type: 'manhwa' },
    );
    assert.deepEqual(read('series_status=read&content_rating=all&licensed=1'), NONE);
    assert.deepEqual(read('type=novel&genre=Comedy', SHELF_FILTERS), { genre: 'Comedy', author: '', series_status: '', content_rating: '', licensed: '' }, 'The books have no filter for the type');
});

test("the genres of the address, each one once", () => {
    assert.deepEqual(splitNames(' Comedy,Slice of Life,,Comedy'), ['Comedy', 'Slice of Life']);
    assert.deepEqual(splitNames(''), []);
});

test("a shelf has every genre, and the exact names", () => {
    const matches = (query, item = shelf()) => matchesFilters(item, read(query, SHELF_FILTERS));
    assert.equal(matches(''), true);
    assert.equal(matches('', NOTHING), true);
    assert.equal(matches('genre=Comedy,Slice of Life'), true);
    assert.equal(matches('genre=Comedy,Drama'), false);
    assert.equal(matches('genre=Life'), false, 'A part of a name');
    assert.equal(matches('genre=comedy'), false);
    assert.equal(matches('genre=100%25'), true);
    assert.equal(matches('author=Aki "The Pen" Author'), true);
    assert.equal(matches('author=Aki'), false);
    assert.equal(matches('series_status=releasing&content_rating=safe&licensed=true'), true);
    assert.equal(matches('series_status=completed'), false);
    assert.equal(matches('content_rating=erotica'), false);
    assert.equal(matches('licensed=false'), false);
    assert.equal(matches('licensed=false', shelf({ licensed: false })), true);
    ['genre=Comedy', 'author=A', 'series_status=releasing', 'content_rating=safe', 'licensed=false']
        .forEach(query => assert.equal(matches(query, NOTHING), false, `${query}: a shelf without metadata`));
});

test("the choices are the values of the library, and a filter without any is not there", () => {
    const fields = filterFields(read('', SHELF_FILTERS), valuesOf([
        shelf({ genres: ['Romance', 'comedy'], status: 'completed', content_rating: 'suggestive' }), shelf({ licensed: null }), shelf({ ...NOTHING }),
    ]));
    assert.deepEqual(fields.map(({ name, label, options }) => [name, label, options.map(option => option.label)]), [
        ['genre', 'Genre', ['100%', 'comedy', 'Comedy', 'Romance', 'Slice of Life']],
        ['author', 'Author', ['Aki "The Pen" Author']],
        ['series_status', 'Series status', ['Releasing', 'Completed']],
        ['content_rating', 'Content rating', ['Safe', 'Suggestive']],
        ['licensed', 'English licence', ['Licensed']],
    ]);
    assert.deepEqual(fields[4].options, [{ value: 'true', label: 'Licensed' }]);
    assert.deepEqual(filterFields(read('', SHELF_FILTERS), valuesOf([NOTHING])), []);
});

test("the values that the server lists for the manga", () => {
    const values = { genres: ['Comedy'], authors: [], statuses: ['upcoming'], content_ratings: [], licensed: [true, false], types: ['manhwa', 'manga'] };
    assert.deepEqual(filterFields(read(''), values).map(({ name, options }) => [name, options.map(({ label }) => label)]), [
        ['genre', ['Comedy']], ['series_status', ['Upcoming']], ['licensed', ['Licensed', 'Not licensed']], ['type', ['Manga', 'Manhwa']],
    ]);
});

test("a value in use is among the choices, also when no series has it", () => {
    const fields = filterFields(read('genre=Drama,Comedy&series_status=hiatus', SHELF_FILTERS), {});
    assert.deepEqual(fields.map(({ name, value, options }) => [name, value, options]), [
        ['genre', 'Drama,Comedy', [{ value: 'Comedy', label: 'Comedy' }, { value: 'Drama', label: 'Drama' }]],
        ['series_status', 'hiatus', [{ value: 'hiatus', label: 'Hiatus' }]],
    ]);
});

test("each filter in use, and each genre, can be removed alone", () => {
    assert.deepEqual(filterTags(read('genre=Comedy,Drama&author=Aki&licensed=false&content_rating=safe&type=manga')), [
        { key: 'genre', label: 'Genre: Comedy', left: 'Drama' },
        { key: 'genre', label: 'Genre: Drama', left: 'Comedy' },
        { key: 'author', label: 'Author: Aki' },
        { key: 'content_rating', label: 'Content rating: Safe' },
        { key: 'licensed', label: 'English licence: Not licensed' },
        { key: 'type', label: 'Type: Manga' },
    ]);
    assert.deepEqual(filterTags(read('')), []);
});
