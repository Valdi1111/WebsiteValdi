import assert from "node:assert/strict";
import { test } from "node:test";
import {
    changedMetadata, editedFields, hasMetadata, isChanged, mangaBakaId, mergeFields, mergeLocks, metadataValues, siteOf, touchedFields, withLock,
} from "../../../src/CoreBundle/assets/components/metadata/metadata.js";

test("the id of an address of MangaBaka", () => {
    assert.equal(mangaBakaId('https://mangabaka.org/1995'), 1995);
    assert.equal(mangaBakaId(' mangabaka.org/manga/1995/Frieren-Beyond-Journey-s-End '), 1995);
    assert.equal(mangaBakaId('https://mangabaka.org/1995?tab=works'), 1995);
    assert.equal(mangaBakaId('https://mangabaka.org/novel/84752/Spice-Wolf'), 84752);
});

test("a title, or an address without the id, has none", () => {
    assert.equal(mangaBakaId('Solo Leveling'), null);
    assert.equal(mangaBakaId('86'), null);
    assert.equal(mangaBakaId('https://mangabaka.org/series/9ptzg09/sousou-no-frieren'), null);
});

test("the site of an address, or all of it when the browser cannot read it", () => {
    assert.equal(siteOf('https://www.example.com/title/1?page=2'), 'example.com');
    assert.equal(siteOf('https://read.example.com'), 'read.example.com');
    assert.equal(siteOf('https://example.com:99999/title/1'), 'https://example.com:99999/title/1');
});

const EMPTY = {
    description: null, authors: [], artists: [], genres: [], status: null, year: null, type: null, rating: null, locked: [],
};

test("metadata with locks only have nothing to show", () => {
    assert.equal(hasMetadata(null), false);
    assert.equal(hasMetadata({ ...EMPTY, locked: ['title'] }), false);
    assert.equal(hasMetadata({ ...EMPTY, genres: ['drama'] }), true);
    assert.equal(hasMetadata({ ...EMPTY, year: 2020 }), true);
});

test("a field is locked once", () => {
    assert.deepEqual(withLock(['title'], ['title', 'year'], true), ['title', 'year']);
    assert.deepEqual(withLock(['title', 'year'], ['title'], false), ['year']);
});

test("a form is changed by a value or by a lock", () => {
    const saved = { description: null, authors: ['A'], year: 2020, locked: ['year'] };
    assert.equal(isChanged(saved, { description: '', authors: ['A'], year: 2020, locked: ['year'] }), false);
    assert.equal(isChanged(saved, { description: 'Text', authors: ['A'], year: 2020, locked: ['year'] }), true);
    assert.equal(isChanged(saved, { description: null, authors: ['A', 'B'], year: 2020, locked: ['year'] }), true);
    assert.equal(isChanged(saved, { description: null, authors: ['A'], year: 2020, locked: [] }), true);
    assert.equal(isChanged(saved, { description: null, authors: ['A'], year: 2020, locked: ['cover'] }), true);
});

test("an empty field is the same as null, but zero is a number", () => {
    const opened = { description: null, number: null, plain_number: '', genres: [] };
    assert.deepEqual(editedFields(opened, { description: '', number: undefined, plain_number: '', genres: [] }, Object.keys(opened)), []);
    assert.deepEqual(editedFields(opened, { ...opened, number: 0 }, ['number']), ['number']);
});

const FIELDS = ['description', 'authors', 'year'];
const opened = { description: null, authors: [], year: 2018, locked: ['year'] };
// What a refresh of the metadata wrote after the form was opened
const fresh = { description: 'Read by the refresh', authors: ['A'], year: 2019, type: 'manga', locked: ['year', 'cover'] };

test("what the user left alone is saved as the server has it now", () => {
    assert.deepEqual(mergeFields(opened, opened, fresh, FIELDS), { description: 'Read by the refresh', authors: ['A'], year: 2019 });
    assert.deepEqual(mergeFields(opened, { ...opened, authors: ['Mine'] }, fresh, FIELDS), { description: 'Read by the refresh', authors: ['Mine'], year: 2019 });
});

test("a field the user made empty is saved as null", () => {
    assert.deepEqual(mergeFields({ ...opened, description: 'Old' }, { ...opened, description: '' }, fresh, ['description']), { description: null });
});

test("only the locks the user changed replace the ones of the server", () => {
    assert.deepEqual(mergeLocks(opened, opened, fresh.locked, FIELDS), ['year', 'cover']);
    assert.deepEqual(mergeLocks(opened, { ...opened, authors: ['Mine'], locked: ['year', 'authors'] }, fresh.locked, FIELDS), ['year', 'cover', 'authors']);
    assert.deepEqual(mergeLocks(opened, { ...opened, locked: [] }, fresh.locked, FIELDS), ['cover']);
    // The server locked it meanwhile
    assert.deepEqual(mergeLocks(opened, opened, ['authors'], FIELDS), ['authors']);
});

test("a changed field that the user unlocked stays unlocked, also when its own request locked it", () => {
    const form = { title: 'Mine', locked: [] };
    assert.deepEqual(touchedFields({ title: 'Old', locked: [] }, form, ['title']), ['title']);
    assert.deepEqual(mergeLocks({ title: 'Old', locked: [] }, form, ['title', 'cover'], ['title']), ['cover']);
});

test("the metadata to save after the form of a series", () => {
    const opened = { title: 'A', ...metadataValues({ ...EMPTY, year: 2018, locked: ['year', 'cover'] }) };
    assert.deepEqual(opened.locked, ['year'], "The lock of the cover is not in the form");

    // A refresh found the authors after the form was opened
    const fresh = { ...EMPTY, authors: ['A'], year: 2018, type: 'manga', locked: ['year', 'cover'] };
    assert.equal(changedMetadata(opened, opened, fresh), null);
    assert.deepEqual(changedMetadata(opened, { ...opened, genres: ['Drama'], locked: ['year', 'genres'] }, fresh), {
        description: null, authors: ['A'], artists: [], genres: ['Drama'], status: null, year: 2018, locked: ['year', 'cover', 'genres'],
    });
    assert.deepEqual(changedMetadata(opened, { ...opened, locked: [] }, fresh).locked, ['cover']);
});

test("a series without metadata yet", () => {
    const opened = { title: 'A', ...metadataValues(null) };
    assert.equal(changedMetadata(opened, { ...opened, description: '' }, null), null);
    // The title is saved elsewhere, its lock is here
    assert.deepEqual(changedMetadata(opened, { ...opened, title: 'B', locked: ['title'] }, null), {
        description: null, authors: [], artists: [], genres: [], status: null, year: null, locked: ['title'],
    });
});
