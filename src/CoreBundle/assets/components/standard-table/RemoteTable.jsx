import React, { useState, useEffect, useRef } from "react";
import { Alert, Button } from "antd";
import BaseTable from "@CoreBundle/components/standard-table/BaseTable";
import { applyTableChange, lastPage } from "@CoreBundle/components/standard-table/tableState";

/**
 * A request older than this (ms) no longer holds back the silent reloads: a request that never settles (no timeout
 * in the API client) must not stop the live updates of the table for good
 */
const STUCK_REQUEST_MS = 30000;

/**
 * The query object given to fetchData
 *
 * @param {{current: number, pageSize: number}} pag
 * @param {Object} filt
 * @param {{field?: string, order?: string}} sort
 */
function buildParams(pag, filt, sort) {
    return {
        pagination: { current: pag.current, pageSize: pag.pageSize },
        filters: filt,
        sorter: sort?.field ? { field: sort.field, order: sort.order } : undefined,
    };
}

/**
 * Remote table component fetching data from backend APIs with server-side pagination,
 * sorting, and multi-condition filtering (see the README of this folder for every prop).
 *
 * **Loads.** The rows are loaded when the table mounts, whenever the page, the page size, the filters or the sorter
 * change, and from the toolbar's reload button: these loads show the table spinner, and a failure keeps the rows
 * shown under an alert that says so, until a request succeeds (the error toast, if any, is fetchData's own, e.g. a
 * `withErrorHandling()` API). When the page is past the last one (its rows were deleted meanwhile), the last one loads.
 *
 * **Silent reloads (`reloadSignal`, optional).** When the value of `reloadSignal` changes after the first render
 * (any value: a counter bumped by a live update, for example), the table reloads silently: the same page, filters and
 * sorter, no spinner, and a failure keeps the rows shown without any message. fetchData is then called with a second
 * argument, `{silent: true}`, so that it can skip its own error toast (e.g. call the API without
 * `withErrorHandling()`); the other loads call it with the query only, as before. The first render never reloads (the
 * mount already loads), and leaving the prop out changes nothing.
 *
 * **Request sequencing.** Every request (normal or silent) is numbered; only the answer of the newest one is applied
 * and may stop the spinner. An older answer arriving late never overwrites newer rows, and never clears the spinner of
 * a newer load (e.g. a page change while a reload ran). At most one silent reload runs at a time, plus one queued: the
 * signals that arrive meanwhile are merged into the queued one. A silent reload also waits while a normal load runs,
 * and runs once it is over (that load may have been sent before the change it would miss); a normal load started
 * while a silent reload runs makes the silent answer obsolete. A request still pending after 30 s (STUCK_REQUEST_MS)
 * no longer holds the silent reloads back, so a request that never settles cannot stop them for good. An answer that
 * cannot be read is ignored like a failure. A silent reload reads the current page, filters,
 * sorter and fetchData when it starts, never the ones of the render that queued it.
 *
 * @param {Object} props
 * @param {(params: {pagination: Object, filters: Object, sorter: ?Object}, options?: {silent: boolean}) => Promise<{data: {rows: Object[], count: number, total_count?: number}}>} props.fetchData
 *        loads one page; `options` is given only to the silent reloads, as `{silent: true}`
 * @param {*} [props.reloadSignal] reloads the table silently each time it changes after the first render
 */
export default function RemoteTable({
                                        columns: initialColumns = [],
                                        fetchData,
                                        reloadSignal,
                                        rowKey = "id",
                                        styles = {},
                                        title,
                                        subtitle,
                                        extraToolbarActions = null,
                                        fillHeight = false,
                                        compactHeaderOnMobile = false,
                                        collapseHeaderActionsOnMobile = true,
                                        onRow,
                                        components,
                                        rowClassName,
                                        scroll,
                                        sticky,
                                        size = "middle",
                                    }) {
    const [data, setData] = useState([]);
    const [total, setTotal] = useState(0); // Current filtered count
    const [unfilteredTotal, setUnfilteredTotal] = useState(0); // Global table total
    const [loading, setLoading] = useState(false);
    // The rows shown are not the ones asked for: the last load failed
    const [failed, setFailed] = useState(false);

    const [pagination, setPagination] = useState({ current: 1, pageSize: 10 });
    const [filters, setFilters] = useState({});

    // Initialize sorter state by extracting the defaultSortOrder declared on initialColumns
    const [sorter, setSorter] = useState(() => {
        const defaultCol = initialColumns.find((c) => Boolean(c.defaultSortOrder));
        if (defaultCol) {
            return {
                field: defaultCol.dataIndex,
                order: defaultCol.defaultSortOrder,
            };
        }
        return {};
    });

    // The number of the newest request (normal or silent): only its answer is applied
    const requestSeq = useRef(0);
    // Normal loads not settled yet, and since when (the first of them): a silent reload waits for them
    const loudPending = useRef(0);
    const loudSince = useRef(0);
    // The silent reload running (its number and start), and whether another one is queued behind it
    const silentState = useRef({ running: false, run: 0, startedAt: 0, queued: false });
    // False once unmounted: late answers and queued reloads do nothing then
    const mounted = useRef(false);
    // What a silent reload reads when it starts (it may have been queued renders ago)
    const latest = useRef(null);
    latest.current = { pagination, filters, sorter, fetchData };

    useEffect(() => {
        mounted.current = true;
        return () => {
            mounted.current = false;
        };
    }, []);

    const isNewest = (seq) => mounted.current && seq === requestSeq.current;

    const applyResult = (res, page) => {
        const rows = res.data.rows || [];
        const count = res.data.count ?? 0;
        setTotal(count);
        // Fall back to count if backend does not yet return total_count
        setUnfilteredTotal(res.data.total_count ?? count);
        setFailed(false);
        const last = lastPage(count, page.pageSize);
        if (rows.length === 0 && page.current > last) {
            // Past the end: the rows shown stay until the ones of the last page arrive
            setPagination((prev) => ({ ...prev, current: last }));
        } else {
            setData(rows);
        }
    };

    // Silent reload (reloadSignal): same page, filters and sorter, no spinner, failures ignored. One at a time plus
    // one queued, and never while a normal load runs (see the component doc)
    const silentReload = () => {
        const state = silentState.current;
        if (!mounted.current) {
            return;
        }
        const now = Date.now();
        // A request stuck for longer than STUCK_REQUEST_MS is given up (its late answer is not the newest any more)
        const silentBusy = state.running && now - state.startedAt < STUCK_REQUEST_MS;
        const loudBusy = loudPending.current > 0 && now - loudSince.current < STUCK_REQUEST_MS;
        if (silentBusy || loudBusy) {
            state.queued = true;
            return;
        }
        const run = state.run + 1;
        Object.assign(state, { running: true, run, startedAt: now, queued: false });
        const { pagination: pag, filters: filt, sorter: sort, fetchData: fetchPage } = latest.current;
        const seq = ++requestSeq.current;
        Promise.resolve()
            .then(() => fetchPage(buildParams(pag, filt, sort), { silent: true }))
            .then((res) => {
                if (isNewest(seq)) {
                    applyResult(res, pag);
                }
            })
            .catch(() => {
                // A failed request, or an answer that cannot be read: keep the rows shown, the next change tries again
            })
            .finally(() => {
                // A reload given up as stuck no longer owns the state
                if (state.run !== run) {
                    return;
                }
                state.running = false;
                if (state.queued) {
                    silentReload();
                }
            });
    };

    // Fetches table rows and total count from backend endpoint (with the spinner)
    const loadData = async (pag = pagination, filt = filters, sort = sorter) => {
        const seq = ++requestSeq.current;
        if (loudPending.current === 0) {
            loudSince.current = Date.now();
        }
        loudPending.current++;
        setLoading(true);
        try {
            const res = await fetchData(buildParams(pag, filt, sort));
            if (isNewest(seq)) {
                applyResult(res, pag);
            }
        } catch {
            if (isNewest(seq)) {
                setFailed(true);
            }
        } finally {
            loudPending.current--;
            // A newer request owns the spinner now
            if (isNewest(seq)) {
                setLoading(false);
            }
            // A silent reload asked for while this load ran
            if (loudPending.current === 0 && silentState.current.queued && !silentState.current.running) {
                silentReload();
            }
        }
    };

    // Re-fetch data whenever pagination, sorting, or serialized filters change
    useEffect(() => {
        loadData(pagination, filters, sorter);
    }, [
        pagination.current,
        pagination.pageSize,
        JSON.stringify(filters),
        sorter?.field,
        sorter?.order,
    ]);

    // Silent reload when reloadSignal changes; the value of the first render is only remembered (the mount loads)
    const seenSignal = useRef(reloadSignal);
    useEffect(() => {
        if (Object.is(seenSignal.current, reloadSignal)) {
            return;
        }
        seenSignal.current = reloadSignal;
        silentReload();
    }, [reloadSignal]);

    // Page, filters or sorter changed in the table
    const handleTableChange = (newPagination, newFilters, newSorter, { action }) => {
        const next = applyTableChange({ pagination, filters, sorter }, { pagination: newPagination, filters: newFilters, sorter: newSorter, action });
        setPagination(next.pagination);
        setFilters(next.filters);
        setSorter(next.sorter);
    };

    // Removes a single filter condition by field name and rule index
    const handleRemoveCondition = (field, ruleIndex) => {
        setFilters((prev) => {
            const currentRules = prev[field];
            if (!currentRules) return prev;

            const updatedRules = currentRules.filter((_, idx) => idx !== ruleIndex);
            const next = { ...prev };
            if (updatedRules.length === 0) {
                delete next[field];
            } else {
                next[field] = updatedRules;
            }
            return next;
        });
        setPagination((prev) => ({ ...prev, current: 1 }));
    };

    // Clears all active filters across every column
    const handleClearAllFilters = () => {
        setFilters({});
        setPagination((prev) => ({ ...prev, current: 1 }));
    };

    // Mobile filter drawer handlers
    const handleApplyMobileFilters = (field, newRuleList) => {
        setFilters((prev) => {
            const next = { ...prev };
            if (!newRuleList || newRuleList.length === 0) {
                delete next[field];
            } else {
                next[field] = newRuleList;
            }
            return next;
        });
        setPagination((prev) => ({ ...prev, current: 1 }));
    };

    const handleClearMobileFilters = (field) => {
        setFilters((prev) => {
            const next = { ...prev };
            delete next[field];
            return next;
        });
        setPagination((prev) => ({ ...prev, current: 1 }));
    };

    return (
        <BaseTable
            columns={initialColumns}
            dataSource={data}
            total={total}
            unfilteredTotal={unfilteredTotal}
            loading={loading}
            pagination={pagination}
            filters={filters}
            sorter={sorter}
            rowKey={rowKey}
            styles={{
                tablePaginationStyle: {
                    marginBottom: 0,
                    ...styles.tablePaginationStyle,
                },
                ...styles
            }}
            title={title}
            subtitle={subtitle}
            extraToolbarActions={extraToolbarActions}
            fillHeight={fillHeight}
            compactHeaderOnMobile={compactHeaderOnMobile}
            collapseHeaderActionsOnMobile={collapseHeaderActionsOnMobile}
            onReload={() => loadData()}
            alert={failed && <Alert
                type="warning"
                showIcon
                title={data.length > 0
                    ? "The rows could not be loaded: these are the previous ones."
                    : "The rows could not be loaded."}
                action={<Button size="small" onClick={() => loadData()}>Try again</Button>}
            />}
            onChange={handleTableChange}
            onRemoveCondition={handleRemoveCondition}
            onClearAllFilters={handleClearAllFilters}
            onApplyMobileFilters={handleApplyMobileFilters}
            onClearMobileFilters={handleClearMobileFilters}
            onRow={onRow}
            components={components}
            rowClassName={rowClassName}
            scroll={scroll}
            sticky={sticky}
            size={size}
        />
    );
}
