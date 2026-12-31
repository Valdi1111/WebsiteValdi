import assert from "node:assert/strict";
import { test } from "node:test";
import { byStart, startText } from "../../../src/AnimeBundle/assets/components/dashboard/sequelDates.js";
import { sortRecordsLocally } from "../../../src/CoreBundle/assets/components/standard-table/localTableUtils.js";

test("A date has only what the tracker knows of it", () => {
    assert.equal(startText("2026-10-05"), "5 ott 2026");
    assert.equal(startText("2027-10"), "ott 2027");
    assert.equal(startText("2027"), "2027");
    assert.equal(startText(null), "No date");
});

test("First the sequels to come, with the ones without a date on top, then the newest", () => {
    const dates = ["2019", "2027-10", null, "2026-11-02", "2027-10-05", "2020-01-17"];

    const sorted = sortRecordsLocally(
        dates.map(date => ({ start_date: date })),
        { field: "start_date", order: "descend" },
        [{ dataIndex: "start_date", sorter: byStart }],
    );

    assert.deepEqual(sorted.map(row => row.start_date), [null, "2027-10-05", "2027-10", "2026-11-02", "2020-01-17", "2019"]);
});
