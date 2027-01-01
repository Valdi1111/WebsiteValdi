import assert from "node:assert/strict";
import { test } from "node:test";
import versionedIcon from "../../../src/GamesBundle/assets/components/game-profile/versionedIcon.js";

test("the address of an icon changes with the day", () => {
    const now = new Date("2027-01-01T21:00:00Z");

    assert.equal(versionedIcon("https://example.com/icon.png", now), "https://example.com/icon.png?v=2027-01-01");
    assert.equal(versionedIcon("https://example.com/icon?size=64", now), "https://example.com/icon?size=64&v=2027-01-01");
});
