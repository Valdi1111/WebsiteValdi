import assert from "node:assert/strict";
import { test } from "node:test";
import { evaluateFilterRule, filterRecordsLocally, sortRecordsLocally } from "../../../src/CoreBundle/assets/components/standard-table/localTableUtils.js";
import { getRuleDescription } from "../../../src/CoreBundle/assets/components/standard-table/tableFilterUtils.js";
import { applyTableChange, lastPage } from "../../../src/CoreBundle/assets/components/standard-table/tableState.js";

const STATE = {
    pagination: { current: 3, pageSize: 20 },
    filters: { title: [{ operator: "like", value: "a" }], hidden: [{ operator: "eq", value: 1 }] },
    sorter: { field: "hidden", order: "descend" },
};

test("a page change keeps the filters and the sorter, also of the hidden columns", () => {
    // antd leaves the hidden columns out
    const next = applyTableChange(STATE, { action: "paginate", pagination: { current: 4, pageSize: 50, total: 9 }, filters: { title: null }, sorter: {} });

    assert.deepEqual(next, { ...STATE, pagination: { current: 4, pageSize: 50 } });
});

test("a sort keeps the page and the filters, and can be removed", () => {
    const sort = (sorter) => applyTableChange(STATE, { action: "sort", pagination: { current: 3, pageSize: 20 }, filters: {}, sorter });

    assert.deepEqual(sort({ field: "title", order: "ascend" }), { ...STATE, sorter: { field: "title", order: "ascend" } });
    assert.deepEqual(sort({ field: undefined, order: undefined }), { ...STATE, sorter: {} });
});

test("a filter goes back to the first page and touches only the visible columns", () => {
    const change = { action: "filter", pagination: {}, sorter: {}, filters: { title: null, status: ["done"], score: [[{ operator: "gt", value: 5 }]] } };

    assert.deepEqual(applyTableChange(STATE, change), {
        pagination: { current: 1, pageSize: 20 },
        filters: { hidden: STATE.filters.hidden, status: [{ operator: "in", value: ["done"] }], score: [{ operator: "gt", value: 5 }] },
        sorter: STATE.sorter,
    });
    assert.equal(applyTableChange({ ...STATE, pagination: false }, change).pagination, false);
});

test("the last page", () => {
    assert.deepEqual([lastPage(0, 20), lastPage(20, 20), lastPage(21, 20)], [1, 1, 2]);
});

test("a number column compares numbers, also when they arrive as strings", () => {
    const column = { filterType: "number" };
    const matches = (value, operator, wanted) => evaluateFilterRule(value, { operator, value: wanted }, column);

    assert.equal(matches("12", "gt", 5), true);
    assert.equal(matches("3", "gt", 5), false);
    assert.equal(matches(0, "eq", 0), true);
});

test("no value is different from every value, and nothing else", () => {
    const column = { filterType: "number" };
    for (const value of [null, undefined, ""]) {
        assert.equal(evaluateFilterRule(value, { operator: "neq", value: 0 }, column), true);
        assert.equal(evaluateFilterRule(value, { operator: "eq", value: 0 }, column), false);
        assert.equal(evaluateFilterRule(value, { operator: "lt", value: 5 }, column), false);
    }
    assert.equal(evaluateFilterRule(null, { operator: "notLike", value: "a" }, { filterType: "text" }), true);
});

test("a unit applies to the typed value", () => {
    const columns = [{ dataIndex: "size", filterType: "number", filterUnit: { label: "MB", size: 1024 * 1024 } }];
    const files = [{ size: 500 }, { size: 3 * 1024 * 1024 }, { type: "folder" }];

    assert.deepEqual(filterRecordsLocally(files, { size: [{ operator: "gt", value: 2 }] }, columns), [files[1]]);
    assert.equal(getRuleDescription({ operator: "gt", value: 2 }, columns[0]), "> 2 MB");
    assert.equal(getRuleDescription({ operator: "between", value: [1, 2] }, columns[0]), "Between [1 - 2] MB");
});

test("an active filter shows the text as it was typed, and the label of a tag", () => {
    assert.equal(getRuleDescription({ operator: "like", value: "shin_x" }, { filterType: "text" }), 'Contains "shin_x"');
    assert.equal(getRuleDescription({ operator: "in", value: ["plan_to_watch"] }, { filterType: "tags" }), "Plan To Watch");
});

test("the rows without a value are the last ones in both directions", () => {
    const rows = [{ v: 2 }, { v: null }, { v: 10 }];
    const sorted = (order) => sortRecordsLocally(rows, { field: "v", order }, []).map((row) => row.v);

    assert.deepEqual([sorted("ascend"), sorted("descend")], [[2, 10, null], [10, 2, null]]);
});
