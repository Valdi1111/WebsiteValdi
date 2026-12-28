import assert from "node:assert/strict";
import { test } from "node:test";
import { toTops } from "../../../src/MangaBundle/assets/utils/pageLayout.js";
import { scrollToShow, shownPage } from "../../../src/MangaBundle/assets/utils/shownPage.js";

const HEIGHT = 900;
const pages = (count, height) => Array.from({ length: count }, () => ({ width: 800, height }));

/** The page shown after a scroll to each page, as the browser does it: whole pixels, no further than the end */
function reached(sizes) {
    const tops = toTops(sizes, 800);
    // The end of the part is at least half as high as the window
    const most = Math.max(0, tops.at(-1) - HEIGHT / 2);
    return sizes.map((_, key) => {
        const scrollTop = Math.max(0, Math.min(Math.round(scrollToShow(key + 1, tops, HEIGHT, most)), most));
        return shownPage(scrollTop, tops, HEIGHT, most);
    });
}

test("every page can be the one shown, also the low ones at the start and at the end", () => {
    const parts = {
        low: pages(20, 300),
        "very low": pages(20, 100),
        "half a window": pages(6, 450),
        high: pages(5, 3000),
        "less than a window": pages(3, 250),
        "a little more than half a window": pages(2, 250),
        "a banner first": [...pages(1, 200), ...pages(4, 3000)],
        "low ones around high ones": [...pages(4, 120), ...pages(2, 3000), ...pages(4, 120)],
    };
    for (const [name, sizes] of Object.entries(parts)) {
        assert.deepEqual(reached(sizes), sizes.map((_, key) => key + 1), name);
    }
});

test("without anything to scroll the first page is shown", () => {
    assert.deepEqual(reached(pages(2, 200)), [1, 1]);
});

test("the page shown never goes back while scrolling down, and is the one in the middle after half a window", () => {
    const tops = toTops(pages(20, 100), 800);
    const most = tops.at(-1) - HEIGHT / 2;
    const shown = Array.from({ length: most + 1 }, (_, scrollTop) => shownPage(scrollTop, tops, HEIGHT, most));

    assert.equal(shown[0], 1);
    assert.equal(shown.at(-1), 20);
    assert.ok(shown.every((page, key) => key === 0 || page >= shown[key - 1]));
    assert.equal(shown[600], 11);
    // Safari scrolls past the start
    assert.equal(shownPage(-50, tops, HEIGHT, most), 1);
});

test("a high page is scrolled to its top", () => {
    const tops = toTops(pages(5, 3000), 800);

    assert.equal(scrollToShow(3, tops, HEIGHT, 14550), 6000);
});
