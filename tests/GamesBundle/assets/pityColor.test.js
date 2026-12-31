import assert from "node:assert/strict";
import { test } from "node:test";
import { getPityColor } from "../../../src/GamesBundle/assets/components/pulls/pityColor.js";

const GREEN = "#52c41a";
const GOLD = "#faad14";
const RED = "#ff4d4f";
const color = (...args) => getPityColor(...args).border;

test("red starts at the soft pity of the banner", () => {
    assert.equal(color(45, 100, 66), GREEN);
    assert.equal(color(46, 100, 66), GOLD);
    assert.equal(color(65, 100, 66), GOLD);
    assert.equal(color(66, 100, 66), RED);
    // Later than 78% of the limit
    assert.equal(color(73, 90, 74), GOLD);
    assert.equal(color(74, 90, 74), RED);
});

test("without a soft pity, red starts after 78% of the limit", () => {
    [null, undefined].forEach((softPity) => {
        assert.equal(color(39, 50, softPity), GOLD);
        assert.equal(color(40, 50, softPity), RED);
    });
});
