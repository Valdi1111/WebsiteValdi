import assert from "node:assert/strict";
import { test } from "node:test";
import { isBehind } from "../../../src/MangaBundle/assets/utils/operations.js";

const run = (status, processed, id = 'a') => ({ id, status, processed });

test("a late answer does not take an operation back", () => {
    assert.equal(isBehind(run('running', 3), run('running', 5)), true);
    assert.equal(isBehind(run('running', 5), run('completed', 5)), true);
});

test("an operation goes on", () => {
    assert.equal(isBehind(run('running', 5), run('running', 5)), false);
    assert.equal(isBehind(run('completed', 5), run('running', 5)), false);
    // The covers wait for the next minute of the worker with some of them made
    assert.equal(isBehind(run('queued', 5), run('running', 5)), false);
});

test("another run, or none any more, is news", () => {
    assert.equal(isBehind(run('queued', 0, 'b'), run('completed', 5)), false);
    assert.equal(isBehind(null, run('running', 5)), false);
    assert.equal(isBehind(run('running', 0), undefined), false);
    assert.equal(isBehind(run('running', 0), null), false);
});
