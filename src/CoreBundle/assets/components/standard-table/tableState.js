/**
 * The state of a table after a change in its header or its pager (antd's onChange). antd gives the filters and the sorter
 * of the visible columns only: just the part that changed is taken, so that a hidden column keeps its filter and its order.
 *
 * @param {{pagination: {current: number, pageSize: number}|false, filters: Object, sorter: Object}} state
 * @param {{pagination: Object, filters: Object, sorter: Object|Object[], action: "paginate"|"sort"|"filter"}} change
 * @returns {{pagination: Object|false, filters: Object, sorter: Object}}
 */
export function applyTableChange({ pagination, filters, sorter }, change) {
    if (change.action === "paginate") {
        return { pagination: { ...pagination, current: change.pagination.current, pageSize: change.pagination.pageSize }, filters, sorter };
    }

    if (change.action === "sort") {
        const active = Array.isArray(change.sorter) ? change.sorter[0] : change.sorter;
        return { pagination, filters, sorter: active?.order ? { field: active.field, order: active.order } : {} };
    }

    const newFilters = { ...filters };
    Object.entries(change.filters || {}).forEach(([key, val]) => {
        if (!val || val.length === 0) {
            delete newFilters[key];
        } else {
            // MultiFilterDropdown gives [[{operator, value}, ...]], the checkboxes of antd ["reading", "completed"]
            newFilters[key] = Array.isArray(val[0]) ? val[0] : [{ operator: "in", value: val }];
        }
    });

    return { pagination: pagination && { ...pagination, current: 1 }, filters: newFilters, sorter };
}

/**
 * @param {number} total number of rows
 * @param {number} pageSize
 * @returns {number} the number of the last page, 1 without rows
 */
export function lastPage(total, pageSize) {
    return Math.max(1, Math.ceil(total / pageSize));
}
