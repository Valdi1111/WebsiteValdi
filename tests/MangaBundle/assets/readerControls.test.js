import assert from "node:assert/strict";
import { test } from "node:test";
import { BOTTOM, blockAt, blockGap, HIDDEN, isAtBar, LEFT, LIGHT, lightOver, NORMAL, RIGHT } from "../../../src/MangaBundle/assets/utils/pageBlocks.js";
import { fitSpread } from "../../../src/MangaBundle/assets/utils/pageLayout.js";
import partOptions from "../../../src/MangaBundle/assets/utils/partOptions.js";
import { firstPages, isNearEnd, isRecent } from "../../../src/MangaBundle/assets/utils/preload.js";
import { layoutOf } from "../../../src/MangaBundle/assets/utils/readingModes.js";
import { createDoubleTap, tapSide } from "../../../src/MangaBundle/assets/utils/taps.js";

test("the gaps never take more than a fifth of the blocks", () => {
    assert.deepEqual([blockGap(1900, 20), blockGap(1900, 153), blockGap(1900, 300), blockGap(1900, 1000)], [3, 2, 1, 0]);
});

test("the block under the pointer, from the right when the reading goes to the left", () => {
    assert.deepEqual([0, 9.9, 10, 99.9].map(x => blockAt(x, 100, 10, false)), [0, 0, 1, 9]);
    assert.deepEqual([0, 9.9, 10, 99.9].map(x => blockAt(x, 100, 10, true)), [9, 9, 8, 0]);
    // The pointer can be on the edge of the window
    assert.deepEqual([-1, 100].map(x => blockAt(x, 100, 10, false)), [0, 9]);
});

test("the next part is loaded in the last 5 pages, or in the last fifth of a short part", () => {
    const first = count => Array.from({ length: count }, (_, key) => key + 1).find(page => isNearEnd(page, count));

    assert.deepEqual([153, 25, 20, 15, 7, 3, 1].map(first), [149, 21, 17, 13, 6, 3, 1]);
});

test("the first images are the ones where the part opens", () => {
    assert.deepEqual(firstPages(1, 40), [1, 2, 3]);
    assert.deepEqual(firstPages(12, 40), [12, 13, 14]);
    assert.deepEqual(firstPages(39, 40), [39, 40]);
});

test("an answer asked ahead opens a part for five minutes", () => {
    assert.equal(isRecent(1000, 1000 + 299_999), true);
    assert.equal(isRecent(1000, 1000 + 300_000), false);
});

test("the middle is the one of the pages, not of the window", () => {
    const window = { left: 0, width: 1920 };
    assert.deepEqual([0.29, 0.31, 0.69, 0.71].map(x => tapSide(x, 1920, window)), ["left", "middle", "middle", "right"]);

    // Next to a panel of 320 pixels the pages end at 1600
    const pages = { left: 0, width: 1600 };
    assert.deepEqual([479, 481, 1119, 1121].map(x => tapSide(x / 1920, 1920, pages)), ["left", "middle", "middle", "right"]);
});

test("two quick taps are a double tap, and a third one starts again", () => {
    const isDouble = createDoubleTap();

    assert.deepEqual([1000, 1200, 1400, 1600, 3000, 3351].map(isDouble), [false, true, false, true, false, false]);
});

test("the options of the parts: without the ones that cannot be read, with what tells the same labels apart", () => {
    const part = (id, label, folder, name, error = null) => ({ id, label, folder, name, error });

    assert.deepEqual(partOptions([
        part(1, "Volume 1", "", "Vol. 1"),
        part(2, "Volume 2", "", "Vol. 2", "Broken archive"),
        part(3, "Chapter 1", "Season 1", "Ch. 1"),
        part(4, "Chapter 1", "Season 2", "Ch. 1"),
        part(5, "Chapter 2", "All", "S1 Ep. 2"),
        part(6, "Chapter 2", "All", "S2 Ep. 2"),
        // The only one left with its label that can be read
        part(7, "Chapter 3", "Season 1", "Ch. 3"),
        part(8, "Chapter 3", "Season 2", "Ch. 3", "Broken archive"),
        { ...part(9, "Chapter 4", "", "Ch. 4"), state: "missing" },
    ]), [
        { value: 1, label: "Volume 1" },
        { value: 3, label: "Chapter 1 (Season 1)" },
        { value: 4, label: "Chapter 1 (Season 2)" },
        { value: 5, label: "Chapter 2 (S1 Ep. 2)" },
        { value: 6, label: "Chapter 2 (S2 Ep. 2)" },
        { value: 7, label: "Chapter 3" },
    ]);
});

test("the pointer reaches the bar at its side, and leaves the one that is open further away", () => {
    const area = { left: 0, right: 1000, bottom: 800 };
    const at = (clientX, clientY, position, style, reached = false) => isAtBar({ clientX, clientY }, area, position, style, reached);

    assert.deepEqual([790, 780].map(y => at(500, y, BOTTOM, NORMAL)), [true, false]);
    assert.deepEqual([780, 750].map(y => at(500, y, BOTTOM, NORMAL, true)), [true, false]);
    assert.deepEqual([775, 760].map(y => at(500, y, BOTTOM, LIGHT, true)), [true, false]);
    assert.deepEqual([735, 720].map(y => at(500, y, BOTTOM, HIDDEN)), [true, false]);
    assert.deepEqual([at(10, 100, LEFT, NORMAL), at(990, 100, LEFT, NORMAL), at(990, 100, RIGHT, NORMAL)], [true, false, true]);
});

test("a light is as long as its block, or as its numbers, and stays within the bar", () => {
    assert.deepEqual(lightOver(2, 1000, 10, 40), { start: 200, length: 100 });
    // Thin blocks: around the middle of the block, except at the two ends
    assert.deepEqual([0, 50, 99].map(index => lightOver(index, 1000, 100, 40)), [
        { start: 0, length: 40 },
        { start: 485, length: 40 },
        { start: 960, length: 40 },
    ]);
});

test("the pages and the direction come from the mode of the series, until the user chooses them", () => {
    assert.deepEqual(["rtl", "ltr", "vertical"].map(mode => layoutOf(mode, null, null)), [
        { vertical: false, rtl: true },
        { vertical: false, rtl: false },
        { vertical: true, rtl: false },
    ]);
    assert.deepEqual(layoutOf("rtl", "strip", null), { vertical: true, rtl: true });
    assert.deepEqual(layoutOf("vertical", "pages", "rtl"), { vertical: false, rtl: true });
});

test("a page is as large as its image, within the limits", () => {
    const none = { width: false, height: false, maxWidth: null, maxHeight: null };
    const fit = (page, limits) => fitSpread([page], { width: 1000, height: 900 }, { ...none, ...limits })[0];
    const large = { width: 1500, height: 3000 };
    const small = { width: 200, height: 300 };

    assert.deepEqual(fit(large, { width: true, height: true }), { width: 450, height: 900 });
    assert.deepEqual(fit(large, { width: true }), { width: 1000, height: 2000 });
    assert.deepEqual(fit(large, {}), large);
    assert.deepEqual(fit(large, { width: true, height: true, maxWidth: 300 }), { width: 300, height: 600 });
    assert.deepEqual(fit(large, { width: true, maxHeight: 800 }), { width: 400, height: 800 });
    assert.deepEqual(fit(small, { width: true, height: true, maxWidth: 800 }), small);
});

test("two pages side by side are as high as each other, and fit together", () => {
    const pages = [{ width: 1000, height: 2000 }, { width: 1500, height: 2000 }];
    const area = { width: 1000, height: 5000 };
    const fit = { width: true, height: true, maxWidth: null, maxHeight: null };

    assert.deepEqual(fitSpread(pages, area, fit), [{ width: 400, height: 800 }, { width: 600, height: 800 }]);
    // A limit in pixels is the one of each page
    assert.deepEqual(fitSpread(pages, area, { ...fit, maxWidth: 300 }), [{ width: 200, height: 400 }, { width: 300, height: 400 }]);
});
