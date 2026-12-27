import React, { useMemo } from "react";
import {Flex, Tag, Space, theme as antdTheme, Tooltip} from "antd";
import { FilterFilled } from "@ant-design/icons";
import Highlighter from "react-highlight-words";
import { formatDateFromIso, formatDateTimeFromIso } from "@CoreBundle/format-utils";
import MultiFilterDropdown from "@CoreBundle/components/standard-table/MultiFilterDropdown";

const ANTD_TAG_COLORS = [
    "blue", "purple", "cyan", "green", "magenta",
    "pink", "red", "orange", "yellow", "volcano", "geekblue", "gold"
];

// Operators that qualify for text search highlight matching
const PARTIAL_TEXT_OPERATORS = ["like", "startsWith", "endsWith", "exact", "notLike"];

/**
 * Resolves a stable color name by hashing the given string value.
 *
 * @param {string} str Target string
 * @returns {string} Ant Design preset color name
 */
function resolveColorByHash(str) {
    let hash = 0;
    for (let i = 0; i < str.length; i++) {
        hash = str.charCodeAt(i) + ((hash << 5) - hash);
    }
    return ANTD_TAG_COLORS[Math.abs(hash) % ANTD_TAG_COLORS.length];
}

const tagCatalogOf = (col) => col.tagCatalog || col.tagColorMap || col.valueEnum || {};
const defaultTagVariant = (col) => col.variant || col.tagVariant;

/**
 * Resolves how a value of a tag column is shown.
 *
 * @param {Object} col Column definition
 * @param {string} valKey The value
 * @param {?string} customFallbackText Label used when the catalog has none
 * @returns {{text: string, color: string, icon: ?React.ReactNode, variant: ?string}} Properties of its tag
 */
function resolveTagProps(col, valKey, customFallbackText = null) {
    const mapped = tagCatalogOf(col)[valKey];
    let text = customFallbackText;
    let color = null;
    let icon = null;
    let variant = defaultTagVariant(col);

    if (typeof mapped === "object" && mapped !== null) {
        text = mapped.text ?? mapped.label ?? text;
        color = mapped.color ?? null;
        icon = mapped.icon ?? null;
        if (mapped.variant) variant = mapped.variant;
    } else if (typeof mapped === "string") {
        color = mapped;
    }

    // Look up human-readable label in col.filters if text was not resolved from catalog
    if (!text && Array.isArray(col.filters)) {
        const filterMatch = col.filters.find((f) => String(f.value) === String(valKey));
        if (filterMatch) {
            text = typeof filterMatch.text === "string" ? filterMatch.text : null;
        }
    }

    if (!text) {
        text = valKey;
    }

    if (!color) {
        if (col.tagColor) {
            color = col.tagColor;
        } else if (col.tagRandomColor) {
            color = resolveColorByHash(valKey);
        } else {
            color = "default";
        }
    }

    return { text, color, icon, variant };
}

/**
 * The entries of the filter of a `filterType: "tags"` column, each one with its colored tag: col.filters when the
 * column has them, otherwise one entry per value of its tag catalog. Used by the filter menu on desktop and by
 * TableMobileFilterDrawer, which receives the column as the page defines it.
 *
 * @param {Object} col Column definition
 * @returns {Array<{value: *, text: React.ReactNode, originalText: string}>}
 */
export function buildTagFilters(col) {
    const rawList = col.filters || Object.entries(tagCatalogOf(col)).map(([key, item]) => ({
        value: item?.value ?? key,
        text: typeof item === "object" ? (item?.text ?? item?.label ?? key) : key,
    }));

    return rawList.map((f) => {
        const originalLabel = typeof f.text === "string" ? f.text : String(f.value);
        const tagProps = resolveTagProps(col, f.value, originalLabel);
        return {
            ...f,
            originalText: originalLabel,
            text: (
                <Tag
                    color={tagProps.color}
                    icon={tagProps.icon}
                    variant={tagProps.variant}
                    style={{ marginInlineEnd: 0 }}
                >
                    {tagProps.text}
                </Tag>
            ),
        };
    });
}

/**
 * Custom hook to prepare columns configuration for Ant Design Table.
 *
 * Handles:
 * - Column visibility filtering and rendering overrides.
 * - Synchronizing controlled sortOrder and filteredValue.
 * - Mobile filter drawer in place of the filter popover.
 * - Tag rendering and color mapping for cell contents and filter menus.
 * - Automatic search text highlighting for partial text filters.
 *
 * @param {Object} params
 * @param {Array<Object>} params.initialColumns Raw column definitions
 * @param {Object} params.columnVisibility Visibility state map
 * @param {Object} params.filters Active filters state map
 * @param {Object} params.sorter Active sorter state
 * @param {boolean} params.isMobile Whether current screen is mobile viewport
 * @param {Function} params.onOpenMobileFilter Callback to trigger the mobile filter drawer
 * @param {string|null} [params.activeOpenColumn] DataIndex of column currently forced open
 * @param {Function} [params.onFilterDropdownOpenChange] Callback when a column dropdown toggles
 * @param {Object|null} [params.targetRuleFocus] Object containing { index, token } to focus and select
 * @returns {Array<Object>} Decorated columns ready for Ant Design Table
 */
export default function useProcessedColumns({
                                                initialColumns,
                                                columnVisibility,
                                                filters,
                                                sorter,
                                                isMobile,
                                                onOpenMobileFilter,
                                                activeOpenColumn = null,
                                                onFilterDropdownOpenChange,
                                                targetRuleFocus = null,
                                            }) {
    // Access active theme tokens for highlighting styling
    const { token } = antdTheme.useToken();
    const highlightBg = token.controlItemBgActiveHover || "#ffe58f";

    return useMemo(() => {
        return initialColumns
            .filter((col) => columnVisibility[col.dataIndex] === true)
            .map((col) => {
                // Explicitly clear any initial `hidden: true` prop so Ant Design does not suppress rendering
                let processed = { ...col, hidden: false };
                const activeColFilters = filters[col.dataIndex];

                // Extract active search words for partial text matching highlighting
                const textSearchTerms = (col.filterType === "text" && Array.isArray(activeColFilters))
                    ? activeColFilters
                        .filter((r) => PARTIAL_TEXT_OPERATORS.includes(r.operator) && r.value)
                        .map((r) => String(r.value))
                    : [];

                // Only generate tags in filter options when filterType is explicitly "tags"
                if (col.filterType === "tags") {
                    processed.filters = buildTagFilters(col);
                }

                // Fully controlled sortOrder for Ant Design
                if (col.sorter) {
                    processed.sortOrder = sorter?.field === col.dataIndex ? sorter.order : null;
                }

                // Fully controlled filteredValue mapping for Ant Design
                if (["text", "number", "date"].includes(col.filterType)) {
                    processed.filteredValue = activeColFilters && activeColFilters.length > 0 ? [activeColFilters] : null;
                } else if (processed.filters) {
                    const inRule = activeColFilters?.find((r) => r.operator === "in");
                    processed.filteredValue = inRule && Array.isArray(inRule.value) ? inRule.value : null;
                }

                // Controlled open state for dropdown via filterDropdownProps to prevent Ant Design deprecation warnings
                if (!isMobile) {
                    const existingFilterDropdownProps = col.filterDropdownProps || {};
                    processed.filterDropdownProps = {
                        destroyOnHidden: true,
                        ...existingFilterDropdownProps,
                        open: activeOpenColumn !== null ? activeOpenColumn === col.dataIndex : existingFilterDropdownProps.open,
                        onOpenChange: (visible) => {
                            existingFilterDropdownProps.onOpenChange?.(visible);
                            onFilterDropdownOpenChange?.(col.dataIndex, visible);
                        },
                    };
                }

                // Header title with active rules badge showing the count of active rules
                const originalTitle = col.title;
                const activeCount = activeColFilters ? activeColFilters.length : 0;

                processed.title = (
                    <Flex vertical gap={2} style={{ lineHeight: 1.2, whiteSpace: "nowrap" }}>
                        <span>{originalTitle}</span>
                        {activeCount > 0 && (
                            <Tag
                                color="blue"
                                style={{
                                    fontSize: 10,
                                    marginRight: 0,
                                    padding: "0 4px",
                                    lineHeight: "16px",
                                    alignSelf: "flex-start",
                                    whiteSpace: "nowrap",
                                }}
                            >
                                {activeCount === 1 ? "1 rule" : `${activeCount} rules`}
                            </Tag>
                        )}
                    </Flex>
                );

                const hasFiltersConfigured = Boolean(
                    ["text", "number", "date"].includes(col.filterType) || processed.filters
                );

                // Unified filter icon to match native Ant Design enum appearance
                processed.filterIcon = (filtered) => (
                    <FilterFilled
                        style={{
                            color: filtered ? "#1677ff" : undefined,
                            // A larger area to tap, which does not move the header
                            ...(isMobile ? { padding: 12, margin: -12 } : {}),
                        }}
                    />
                );

                // Configure filter dropdown based on desktop vs mobile screen
                if (isMobile) {
                    // On mobile, suppress the native popover and open external drawer instead
                    if (hasFiltersConfigured) {
                        processed.filterDropdown = () => null;
                        processed.filterDropdownProps = {
                            open: false,
                            onOpenChange: (visible) => visible && onOpenMobileFilter(col),
                        };
                    }
                } else {
                    // Bind custom multi-filter dropdown for desktop
                    if (["text", "number", "date"].includes(col.filterType)) {
                        processed.filterDropdown = (props) => (
                            <MultiFilterDropdown
                                col={col}
                                {...props}
                                targetRuleFocus={activeOpenColumn === col.dataIndex ? targetRuleFocus : null}
                            />
                        );
                    }
                }

                // Formatters & automatic text search highlighting
                let cellRender = col.render;

                if (!cellRender) {
                    if (col.valueType === "datetime") {
                        cellRender = (val) => (val ? <span>{formatDateTimeFromIso(val)}</span> : "-");
                    } else if (col.valueType === "date") {
                        cellRender = (val) => (val ? <span>{formatDateFromIso(val)}</span> : "-");
                    } else if (col.valueType === "tags") {
                        cellRender = (rawVal) => {
                            if (rawVal === null || rawVal === undefined || rawVal === "") return "-";

                            // 1. Normalize input to an array of raw items
                            let items = rawVal;
                            if (typeof rawVal === "string") {
                                try {
                                    const parsed = JSON.parse(rawVal);
                                    items = Array.isArray(parsed) ? parsed : rawVal.split(",");
                                } catch {
                                    items = rawVal.split(",");
                                }
                            } else if (!Array.isArray(rawVal)) {
                                items = [rawVal];
                            }

                            if (!Array.isArray(items) || items.length === 0) return "-";

                            // 2. Resolve label and color for each item
                            const normalizedTags = items
                                .map((item) => {
                                    if (item === null || item === undefined || item === "") return null;

                                    if (typeof item === "object") {
                                        const text = item.text ?? item.label ?? JSON.stringify(item);
                                        const color = item.color || col.tagColor || (col.tagRandomColor ? resolveColorByHash(String(text)) : "default");
                                        const icon = item.icon || null;
                                        const variant = item.variant || defaultTagVariant(col);
                                        return { text, color, icon, variant };
                                    }

                                    const valKey = typeof item === "string" ? item.trim() : String(item);
                                    if (!valKey) return null;

                                    return resolveTagProps(col, valKey);
                                })
                                .filter(Boolean);

                            if (normalizedTags.length === 0) return "-";

                            return (
                                <Space size={[6, 6]} wrap>
                                    {normalizedTags.map((tag, idx) => (
                                        <Tag
                                            key={`${tag.text}_${idx}`}
                                            color={tag.color}
                                            icon={tag.icon}
                                            variant={tag.variant}
                                            style={{ marginInlineEnd: 0 }}
                                        >
                                            {tag.text}
                                        </Tag>
                                    ))}
                                </Space>
                            );
                        };
                    } else if (textSearchTerms.length > 0) {
                        cellRender = (val) => {
                            if (val === null || val === undefined || val === "") return "-";
                            return (
                                <Highlighter
                                    highlightStyle={{
                                        backgroundColor: highlightBg,
                                        color: "inherit",
                                        borderRadius: "4px",
                                        padding: "1px 2px",
                                    }}
                                    searchWords={textSearchTerms}
                                    autoEscape
                                    textToHighlight={String(val)}
                                />
                            );
                        };
                    }
                } else if (textSearchTerms.length > 0) {
                    const originalCustomRender = cellRender;
                    cellRender = (text, record, index) => {
                        const rendered = originalCustomRender(text, record, index);
                        if (typeof rendered === "string" || typeof rendered === "number") {
                            return (
                                <Highlighter
                                    highlightStyle={{
                                        backgroundColor: highlightBg,
                                        color: "inherit",
                                        borderRadius: "4px",
                                        padding: "1px 2px",
                                    }}
                                    searchWords={textSearchTerms}
                                    autoEscape
                                    textToHighlight={String(rendered)}
                                />
                            );
                        }
                        return rendered;
                    };
                }

                // Wrap rendered cell output in a Tooltip if the column defines tooltipDataIndex or a tooltip resolver callback
                if (col.tooltipDataIndex || typeof col.tooltip === "function") {
                    const baseRender = cellRender || ((val) => val ?? "-");
                    processed.render = (text, record, index) => {
                        const content = baseRender(text, record, index);
                        const tooltipText = typeof col.tooltip === "function"
                            ? col.tooltip(text, record)
                            : record?.[col.tooltipDataIndex];

                        if (tooltipText) {
                            return (
                                <Tooltip title={tooltipText}>
                                    <span style={{ display: "inline-block" }}>{content}</span>
                                </Tooltip>
                            );
                        }
                        return content;
                    };
                } else if (cellRender) {
                    processed.render = cellRender;
                }

                return processed;
            });
    }, [
        initialColumns,
        columnVisibility,
        filters,
        sorter,
        isMobile,
        onOpenMobileFilter,
        activeOpenColumn,
        onFilterDropdownOpenChange,
        targetRuleFocus,
        highlightBg,
    ]);
}
