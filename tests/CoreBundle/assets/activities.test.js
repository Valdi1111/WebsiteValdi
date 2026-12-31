import assert from "node:assert/strict";
import { test } from "node:test";
import { describeAmount, describeProgress, endedSince, hasTrouble, withActivity } from "../../../src/CoreBundle/assets/components/activity/activities.js";

const run = (id, status, processed = 0, key = id) => ({
    id, key, status, processed, total: null, errors_count: 0,
    ended_at: status === 'queued' || status === 'running' ? null : '2026-12-30T05:00:00+01:00',
});
const states = activities => activities.map(({ id, status, processed }) => `${id} ${status} ${processed}`);

test("a late state does not take an operation back", () => {
    const running = [run('a', 'running', 5)];
    assert.equal(withActivity(running, run('a', 'running', 3)), running);
    const completed = [run('a', 'completed', 5)];
    assert.equal(withActivity(completed, run('a', 'running', 5)), completed);
    // The server read it before its end
    assert.equal(withActivity(completed, run('a', 'interrupted', 5)), completed);
    const stopped = [run('a', 'stopped')];
    assert.equal(withActivity(stopped, run('a', 'running')), stopped);
});

test("an operation goes on", () => {
    assert.deepEqual(states(withActivity([run('a', 'running', 5)], run('a', 'completed', 5))), ['a completed 5']);
    // The covers wait for the next minute of the worker with some of them made
    assert.deepEqual(states(withActivity([run('a', 'running', 5)], run('a', 'queued', 5))), ['a queued 5']);
    // Its worker was only slow
    assert.deepEqual(states(withActivity([run('a', 'interrupted', 5)], run('a', 'running', 6))), ['a running 6']);
});

test("the ones that go on keep their place, before the ones that ended", () => {
    const known = [run('a', 'running'), run('b', 'queued'), run('c', 'completed')];

    assert.deepEqual(states(withActivity(known, run('a', 'running', 1))), ['a running 1', 'b queued 0', 'c completed 0']);
    assert.deepEqual(states(withActivity(known, run('d', 'queued'))), ['a running 0', 'b queued 0', 'd queued 0', 'c completed 0']);
    const failed = { ...run('a', 'failed'), ended_at: '2026-12-30T05:01:00+01:00' };
    assert.deepEqual(states(withActivity(known, failed)), ['b queued 0', 'a failed 0', 'c completed 0'], 'The last one that ended comes first');
});

test("another run takes the place of one that was interrupted", () => {
    const known = [run('a', 'running', 5, 'scan.1'), run('b', 'running', 5, 'scan.2'), run('c', 'completed', 5, 'scan.1')];

    assert.deepEqual(states(withActivity(known, run('d', 'queued', 0, 'scan.1'))), ['b running 5', 'd queued 0', 'c completed 5']);
});

test("a run that ends takes the place of the one before", () => {
    const known = [run('a', 'running', 5, 'covers'), run('b', 'failed', 5, 'scan.1'), run('c', 'completed', 5, 'covers')];

    assert.deepEqual(states(withActivity(known, run('a', 'running', 6, 'covers'))), ['a running 6', 'b failed 5', 'c completed 5']);
    assert.deepEqual(states(withActivity(known, run('a', 'completed', 6, 'covers'))), ['a completed 6', 'b failed 5']);
});

test("only the last ones that ended stay", () => {
    const activities = Array.from({ length: 12 }, (_, i) => ({ ...run(`${i}`, 'completed'), ended_at: `2026-12-30T05:${10 + i}:00+01:00` }))
        .reduce(withActivity, []);

    assert.deepEqual([activities.length, activities[0].id, activities.at(-1).id], [10, '11', '2']);
});

test("what went wrong", () => {
    assert.equal(hasTrouble(run('a', 'failed')), true);
    assert.equal(hasTrouble(run('a', 'interrupted')), true);
    assert.equal(hasTrouble({ ...run('a', 'completed'), errors_count: 1 }), true);
    assert.equal(hasTrouble(run('a', 'completed')), false);
    assert.equal(hasTrouble({ ...run('a', 'stopped'), errors_count: 1 }), false, 'Somebody wanted it');
    assert.equal(hasTrouble({ ...run('a', 'running'), errors_count: 1 }), false, 'Its details come at the end');
});

test("how far an operation is", () => {
    const describe = (status, processed, total) => describeProgress({ ...run('a', status, processed), total });

    assert.equal(describe('queued', 0, 120), 'Waiting');
    assert.equal(describe('running', 0, 0), 'Running', 'It has not counted yet');
    assert.equal(describe('running', 34, 120), '34 / 120');
    assert.equal(describe('queued', 34, 120), '34 / 120', 'It waits for its next turn on the worker');
    assert.equal(describe('running', 34, null), '34');
    assert.equal(describe('running', 0, null), 'Running');
});

test("the numbers of a copy are bytes", () => {
    const copy = { ...run('a', 'running', 3.2 * 1024 ** 3), total: 20 * 1024 ** 3, in_bytes: true };

    assert.equal(describeProgress(copy), '3.2 GB / 20 GB');
    assert.equal(describeProgress({ ...copy, status: 'queued', processed: 0 }), 'Waiting');
    assert.equal(describeAmount({ ...copy, status: 'stopped', processed: 0 }), '0 B / 20 GB');
});

test("the operations that ended meanwhile", () => {
    const before = [run('a', 'running'), run('b', 'queued'), run('c', 'completed'), run('d', 'interrupted')];
    const now = [run('b', 'running'), run('a', 'stopped'), run('c', 'completed'), run('d', 'completed'), run('e', 'failed'), run('f', 'queued')];

    // `e` began and ended between two answers of the server, the worker of `d` was only slow
    assert.deepEqual(endedSince(before, now).map(({ id }) => id), ['a', 'd', 'e']);
    assert.deepEqual(endedSince(now, now), []);
});
