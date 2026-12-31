import React, { useState, useMemo } from "react";
import BaseTable from "@CoreBundle/components/standard-table/BaseTable";
import { filterRecordsLocally, sortRecordsLocally } from "@CoreBundle/components/standard-table/localTableUtils";
import { applyTableChange, lastPage } from "@CoreBundle/components/standard-table/tableState";

/**
 * LocalTable component managing in-memory filtering, sorting, and pagination
 * on client-side datasets while sharing the unified BaseTable presentation.
 */
export default function LocalTable({
                                       columns: initialColumns = [],
                                       dataSource = [],
                                       rowKey = "id",
                                       loading = false,
                                       pagination: initialPagination = { current: 1, pageSize: 10 },
                                       defaultFilters = {},
                                       styles = {},
                                       title,
                                       subtitle,
                                       extraToolbarActions = null,
                                       fillHeight = false,
                                       compactHeaderOnMobile = false,
                                       collapseHeaderActionsOnMobile = true,
                                       onReload,
                                       alert = null,
                                       emptyText,
                                       onRow,
                                       rowSelection,
                                       components,
                                       rowClassName,
                                       scroll,
                                       sticky,
                                       size = "middle",
                                       bottomBar = null,
                                       renderRows = null,
                                   }) {
    const isPaginationEnabled = initialPagination !== false;

    const [pagination, setPagination] = useState(() => {
        if (!isPaginationEnabled) return false;
        return {
            current: initialPagination.current || 1,
            pageSize: initialPagination.pageSize || 10,
        };
    });

    const [filters, setFilters] = useState(defaultFilters);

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

    // 1. Apply in-memory filtering
    const filteredData = useMemo(() => {
        return filterRecordsLocally(dataSource, filters, initialColumns);
    }, [dataSource, filters, initialColumns]);

    // 2. Apply in-memory sorting
    const sortedData = useMemo(() => {
        return sortRecordsLocally(filteredData, sorter, initialColumns);
    }, [filteredData, sorter, initialColumns]);

    const total = filteredData.length;
    // The last page when the current one is past the end (its rows are gone)
    const currentPage = pagination && Math.min(pagination.current, lastPage(total, pagination.pageSize));

    // 3. Slice records for the current page if pagination is enabled
    const paginatedData = useMemo(() => {
        if (!isPaginationEnabled || !pagination) {
            return sortedData;
        }
        const start = (currentPage - 1) * pagination.pageSize;
        return sortedData.slice(start, start + pagination.pageSize);
    }, [sortedData, pagination, currentPage, isPaginationEnabled]);

    const unfilteredTotal = dataSource.length;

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
        if (isPaginationEnabled) {
            setPagination((prev) => ({ ...prev, current: 1 }));
        }
    };

    // Clears all active filters across every column
    const handleClearAllFilters = () => {
        setFilters({});
        if (isPaginationEnabled) {
            setPagination((prev) => ({ ...prev, current: 1 }));
        }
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
        if (isPaginationEnabled) {
            setPagination((prev) => ({ ...prev, current: 1 }));
        }
    };

    const handleClearMobileFilters = (field) => {
        setFilters((prev) => {
            const next = { ...prev };
            delete next[field];
            return next;
        });
        if (isPaginationEnabled) {
            setPagination((prev) => ({ ...prev, current: 1 }));
        }
    };

    return (
        <BaseTable
            columns={initialColumns}
            dataSource={paginatedData}
            total={total}
            unfilteredTotal={unfilteredTotal}
            loading={loading}
            pagination={pagination && { ...pagination, current: currentPage }}
            filters={filters}
            sorter={sorter}
            rowKey={rowKey}
            styles={styles}
            title={title}
            subtitle={subtitle}
            extraToolbarActions={extraToolbarActions}
            fillHeight={fillHeight}
            compactHeaderOnMobile={compactHeaderOnMobile}
            collapseHeaderActionsOnMobile={collapseHeaderActionsOnMobile}
            onReload={onReload}
            alert={alert}
            emptyText={emptyText}
            onChange={handleTableChange}
            onRemoveCondition={handleRemoveCondition}
            onClearAllFilters={handleClearAllFilters}
            onApplyMobileFilters={handleApplyMobileFilters}
            onClearMobileFilters={handleClearMobileFilters}
            // The rows shown, filtered and sorted as the user sees them, for a selection from one row to another
            onRow={onRow && ((record, index) => onRow(record, index, sortedData))}
            // The rows of another page, or hidden by a filter, stay selected
            rowSelection={rowSelection && { preserveSelectedRowKeys: true, ...rowSelection }}
            components={components}
            rowClassName={rowClassName}
            scroll={scroll}
            sticky={sticky}
            size={size}
            bottomBar={typeof bottomBar === "function" ? bottomBar(sortedData) : bottomBar}
            renderRows={renderRows}
        />
    );
}
