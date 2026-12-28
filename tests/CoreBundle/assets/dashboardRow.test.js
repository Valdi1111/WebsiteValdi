import assert from "node:assert/strict";
import { test } from "node:test";
import { rowEnds, scrollTarget } from "../../../src/CoreBundle/assets/components/dashboard/rowScroll.js";

// Cards of 150 px with 12 px between them: 6 of them fit in 1000 px
const target = (scrollLeft, direction, clientWidth = 1000) => scrollTarget({ scrollLeft, clientWidth }, 150, 12, direction);

test("an arrow moves by the cards that are shown whole", () => {
    assert.equal(target(0, 1), 6 * 162);
    assert.equal(target(6 * 162, 1), 12 * 162);
    assert.equal(target(12 * 162, -1), 6 * 162);
    assert.equal(target(2 * 162, -1), 0);
});

test("a row left between two cards skips none and is aligned again", () => {
    // From 2.6 cards the whole ones are 3 to 7: the eighth is shown in part
    assert.equal(target(2.6 * 162, 1), 8 * 162);
    assert.equal(target(8.6 * 162, -1), 3 * 162);
});

test("a position rounded by the browser is the one of its card", () => {
    // One card at a time: it must not stay where it is
    assert.equal(target(161.5, 1, 100), 2 * 162);
    assert.equal(target(2 * 162 + 0.4, -1, 100), 162);
});

test("the ends of a row", () => {
    const ends = (scrollLeft, scrollWidth) => rowEnds({ scrollLeft, clientWidth: 1000, scrollWidth });
    assert.deepEqual(ends(0, 3000), { start: true, end: false });
    assert.deepEqual(ends(500, 3000), { start: false, end: false });
    assert.deepEqual(ends(1999.4, 3000), { start: false, end: true });
    assert.deepEqual(ends(0, 1000), { start: true, end: true }, "every card fits");
});
