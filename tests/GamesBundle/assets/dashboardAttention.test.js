import assert from "node:assert/strict";
import { afterEach, beforeEach, mock, test } from "node:test";
import { attentionLevel, isUrgent } from "../../../src/GamesBundle/assets/components/dashboard/dashboardAttention.js";

const NOW = "2026-12-27T20:00:00+01:00";

beforeEach(() => mock.timers.enable({ apis: ["Date"], now: new Date(NOW) }));
afterEach(() => mock.timers.reset());

const section = (key, endsAt = null, attention = true, urgentFrom = null) => ({ key, attention, available: true, ends_at: endsAt, urgent_from: urgentFrom });

test("stamina, dailies and check-in are urgent whenever they ask for attention", () => {
    ["stamina", "dailies", "check_in"].forEach((key) => {
        assert.equal(isUrgent(section(key)), true, key);
        assert.equal(isUrgent(section(key, null, false)), false, key);
    });
});

test("weeklies are urgent in the 24 hours before their reset", () => {
    assert.equal(isUrgent(section("weeklies", "2026-12-28T20:00:01+01:00")), false);
    assert.equal(isUrgent(section("weeklies", "2026-12-28T20:00:00+01:00")), true);
    assert.equal(isUrgent(section("weeklies", "2026-12-28T04:00:00+01:00")), true);
    assert.equal(isUrgent(section("weeklies", "2026-12-28T04:00:00+01:00", false)), false);
});

test("endgames are urgent from the moment the server says, until the end of their period", () => {
    const end = "2027-01-05T04:00:00+01:00";
    assert.equal(isUrgent(section("endgames", end, true, "2026-12-27T20:00:01+01:00")), false);
    assert.equal(isUrgent(section("endgames", end, true, NOW)), true);
    assert.equal(isUrgent(section("endgames", end, false, NOW)), false);
    assert.equal(isUrgent(section("endgames", NOW, true, "2026-12-24T20:00:00+01:00")), false);
});

test("a section is not urgent after its end, without a known end, or when it only lasts", () => {
    assert.equal(isUrgent(section("weeklies", NOW)), false);
    assert.equal(isUrgent(section("weeklies")), false);
    assert.equal(isUrgent(section("expeditions")), false);
});

test("urgent weeklies give the card a warning", () => {
    const status = (sections) => ({ error: null, data: { error: null, account: { problem: null, warning: null }, sections } });

    // Second place: the position in the list must not count
    assert.equal(attentionLevel(status([section("stamina", null, false), section("weeklies", "2026-12-28T04:00:00+01:00")])), "warning");
    assert.equal(attentionLevel(status([section("stamina", null, false), section("weeklies", "2027-01-04T04:00:00+01:00")])), null);
});
