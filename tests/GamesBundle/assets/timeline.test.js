import assert from "node:assert/strict";
import { test } from "node:test";
import { buildAxis, endingSoon, findTimeline, formatTimeLeft, positionOn, stateOf, titleOf } from "../../../src/GamesBundle/assets/components/timeline/timeline.js";

const HOUR = 60 * 60 * 1000;
const NOW = Date.parse("2027-01-04T12:00:00+01:00");

const entry = (start, end, more = {}) => ({ id: 1, kind: "event", category: null, name: "Event", start_at: start, end_at: end, ...more });
const timeline = (key, ...entries) => ({ key, name: key, entries });

test("the time left shows its two largest units", () => {
    assert.equal(formatTimeLeft(57.6 * HOUR), "2d 9h");
    assert.equal(formatTimeLeft(9.6 * HOUR), "9h 36m");
    assert.equal(formatTimeLeft(0.6 * HOUR), "36m");
    assert.equal(formatTimeLeft(-HOUR), "0m");
});

test("the address names a timeline by its key or by a profile", () => {
    const timelines = [{ key: "gi:+01:00:EU", profiles: ["hoyoverse:10", "hoyoverse:12"] }, { key: "ake:-05:00:US_EU", profiles: ["gryphline:20"] }];

    assert.equal(findTimeline(timelines, "#" + encodeURIComponent("ake:-05:00:US_EU")), timelines[1]);
    assert.equal(findTimeline(timelines, "#gryphline:20"), timelines[1]);
    assert.equal(findTimeline(timelines, "#hoyoverse:99"), timelines[0]);
    assert.equal(findTimeline(timelines, ""), timelines[0]);
    assert.equal(findTimeline([], "#gryphline:20"), undefined);
});

test("an entry is ending soon in its last three days, once it has started", () => {
    assert.deepEqual(stateOf(entry("2027-01-01T00:00:00Z", "2027-01-07T12:00:01+01:00"), NOW), { state: "running", text: "3d 0h left" });
    assert.equal(stateOf(entry("2027-01-01T00:00:00Z", "2027-01-07T12:00:00+01:00"), NOW).state, "soon");
    assert.deepEqual(stateOf(entry("2027-01-05T12:00:00+01:00", "2027-01-06T12:00:00+01:00"), NOW), { state: "upcoming", text: "Starts in 1d 0h" });
    assert.equal(stateOf(entry("2027-01-01T00:00:00Z", "2027-01-04T12:00:00+01:00"), NOW).state, "ended");
});

test("the dashboard gets a group per game, kind and end, the nearest end first", () => {
    const start = "2026-12-20T00:00:00Z";
    const groups = endingSoon([
        timeline("ake", entry(start, "2027-01-06T22:00:00Z", { name: "A" }), entry(start, "2027-01-06T22:00:00Z", { name: "B" }), entry(start, "2027-02-01T09:00:00Z", { name: "C" })),
        timeline("gi", entry(start, "2027-01-05T16:59:59Z", { name: "Anastasya", kind: "banner", category: "character" }), entry(start, "2027-01-05T16:59:59Z", { name: "Silverdawn", kind: "banner", category: "weapon" })),
    ], NOW);

    assert.deepEqual(groups.map(({ timeline: { key }, kind, names }) => [key, kind, names]), [["gi", "banner", ["Anastasya"]], ["ake", "event", ["A", "B"]]]);
});

test("a weapon banner that ends alone is told too", () => {
    const groups = endingSoon([timeline("ake", entry("2026-12-20T00:00:00Z", "2027-01-06T22:00:00Z", { kind: "banner", category: "weapon" }))], NOW);

    assert.equal(groups.length, 1);
});

test("the server is in the title only for a game played on several", () => {
    const [europe, america, other] = [{ game: "gi", name: "Genshin Impact", region: "EU" }, { game: "gi", name: "Genshin Impact", region: "NA" }, { game: "ww", name: "Wuthering Waves", region: "Europe" }];

    assert.deepEqual([europe, other].map((timeline) => titleOf(timeline, [europe, america, other])), ["Genshin Impact · EU", "Wuthering Waves"]);
});

test("the axis starts ten days ago and ends with the last day that has an entry, within its limit", () => {
    const axis = buildAxis([entry("2027-01-01T00:00:00", "2027-01-20T10:00:00")], Date.parse("2027-01-04T12:00:00"));
    assert.equal(axis.start, Date.parse("2026-12-25T00:00:00"));
    assert.equal(axis.end, Date.parse("2027-01-21T00:00:00"));
    assert.deepEqual(axis.ticks.map(({ label }) => label), ["28 Dec", "4 Jan", "11 Jan", "18 Jan"]);

    const long = buildAxis([entry("2027-01-01T00:00:00", "2027-06-01T00:00:00")], Date.parse("2027-01-04T12:00:00"));
    assert.equal(long.end, Date.parse("2027-02-18T00:00:00"));
});

test("what is out of the axis is on its edge", () => {
    const axis = { start: 0, end: 200 };
    assert.deepEqual([-10, 50, 300].map((at) => positionOn(axis, at)), [0, 25, 100]);
});
