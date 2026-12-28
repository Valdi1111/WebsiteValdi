import assert from "node:assert/strict";
import { test } from "node:test";
import { checkPart, toReading, startOf, topOf, typedPage } from "../../../src/MangaBundle/assets/utils/place.js";

const PAGES = Array.from({ length: 40 }, () => ({ width: 800, height: 1200 }));
const progress = (page, offset = 0, finished = false, lastRead = "2026-12-28T20:00:00+01:00") => ({ page, offset, finished, last_read: lastRead });
const part = (saved = null, version = "a") => ({ id: 7, page_count: 40, pages: PAGES, version, progress: saved });

test("a part opens at the place saved, and from the start when it is new or was read to its end", () => {
    assert.deepEqual(startOf(part()), topOf(1));
    assert.deepEqual(startOf(part(progress(12, 0.4))), { page: 12, at: { page: 12, offset: 0.4 } });
    assert.deepEqual(startOf(part(progress(40, 0, true))), topOf(1));
    // Read again, up to there
    assert.equal(startOf(part(progress(12, 0, true))).page, 12);
    // Some pages are gone since
    assert.equal(startOf(part(progress(60))).page, 40);
});

test("a part opened from an answer asked ahead saves nothing until the server has answered again", () => {
    const reading = toReading(part(), false);
    assert.equal(reading.checked, false);

    // The user has turned some pages meanwhile
    const moved = { ...reading, place: topOf(3), sizes: [...PAGES] };
    const fresh = part();
    assert.deepEqual(checkPart(moved, fresh), { ...moved, part: fresh, checked: true });
});

test("a place saved meanwhile is not lost", () => {
    const reading = { ...toReading(part(progress(5)), false), place: topOf(6) };
    const fresh = part(progress(31, 0.2, false, "2026-12-28T20:03:00+01:00"));
    const checked = checkPart(reading, fresh);

    assert.deepEqual(checked.place, { page: 31, at: { page: 31, offset: 0.2 } });
    assert.equal(checked.checked, true);
    assert.equal(checked.opening, reading.opening + 1);
});

test("a part whose pages have changed opens again, where the user has read to", () => {
    const pages = PAGES.slice(0, 30);
    const changed = { ...part(null, "b"), pages, page_count: 30 };
    const check = at => checkPart({ ...toReading(part(), false), place: { page: at.page, at } }, changed);

    const checked = check({ page: 9, offset: 0.3 });
    assert.equal(checked.sizes, pages);
    assert.equal(checked.opening, 1);
    assert.equal(checked.checked, true);
    assert.deepEqual(checked.place, { page: 9, at: { page: 9, offset: 0.3 } });
    // That page is gone
    assert.deepEqual(check({ page: 35, offset: 0 }).place, topOf(30));
});

test("a typed page is the nearest one there is", () => {
    assert.deepEqual(["12", " 12 ", "0", "999"].map(text => typedPage(text, 153)), [12, 12, 1, 153]);
    assert.deepEqual(["", "  ", "12a", "-3", "1.5"].map(text => typedPage(text, 153)), [null, null, null, null, null]);
});
