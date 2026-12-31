import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import usePageGap from "@CoreBundle/components/layout/usePageGap";
import { CardSizeSlider } from "@BooksBundle/components/library/list/useCardSize";
import { FilterOutlined, SortAscendingOutlined, SortDescendingOutlined } from "@ant-design/icons";
import { Badge, Button, Flex, Popover, Select, Tag, Tooltip, Typography } from "antd";
import React from "react";

/**
 * The sort of a list and its direction, in the toolbar of the books and of the manga.
 *
 * @param {{value: string, label: string}[]} sorts
 * @param {string} value
 * @param {boolean} descending
 * @param {(value: string) => void} onSort
 * @param {(order: 'asc'|'desc') => void} onOrder
 */
export function SortControl({ sorts, value, descending, onSort, onOrder }) {
    const isMobile = useIsMobile();

    return <Flex gap={4}>
        <Select
            value={value}
            onChange={onSort}
            options={sorts.map(({ value, label }) => ({ value, label }))}
            style={{ width: isMobile ? 140 : 160 }}
            aria-label="Sort by"
        />
        <Tooltip title={descending ? 'Descending' : 'Ascending'}>
            <Button
                icon={descending ? <SortDescendingOutlined/> : <SortAscendingOutlined/>}
                onClick={() => onOrder(descending ? 'asc' : 'desc')}
                aria-label="Reverse the order"
            />
        </Tooltip>
    </Flex>;
}

/**
 * A filter of FiltersButton, with its name above it
 */
export function FilterField({ label, children }) {
    return <div>
        <Typography.Text type="secondary" style={{ fontSize: 12 }}>{label}</Typography.Text>
        {children}
    </div>;
}

/**
 * The button that opens the filters of a list, with the number of the ones in use. On a phone the size of the covers is
 * in there too.
 *
 * @param {number} count
 * @param {number} [width] of the filters, when the screen has room for it
 * @param {React.ReactNode} children a FilterField for each filter
 */
export function FiltersButton({ count, width = 300, children }) {
    const isMobile = useIsMobile();

    return <Popover
        trigger="click"
        // On a phone the button is in the middle of the row: only the centered placement is moved back inside the screen
        placement={isMobile ? 'bottom' : 'bottomRight'}
        title={isMobile ? 'Filters and view' : 'Filters'}
        content={<Flex vertical gap={12} style={{ width: isMobile ? `min(${width}px, 100vw - 40px)` : width }}>
            {children}
            {isMobile && <FilterField label="Cover size"><CardSizeSlider width="100%"/></FilterField>}
        </Flex>}
    >
        <Badge count={count} size="small">
            <Button icon={<FilterOutlined/>}>Filters</Button>
        </Badge>
    </Popover>;
}

/**
 * The search and the filters in use, below the toolbar: each one can be removed, or all of them.
 *
 * @param {{key: string, label: string}[]} filters
 * @param {(key: string) => void} onRemove
 * @param {() => void} onClear
 */
export function ActiveFilters({ filters, onRemove, onClear }) {
    const gap = usePageGap(12);
    if (filters.length === 0) {
        return null;
    }
    return <Flex gap={6} wrap style={{ marginBottom: gap }}>
        {filters.map(({ key, label }) => <Tag key={key} closable onClose={() => onRemove(key)}>{label}</Tag>)}
        {filters.length > 1 && <Button size="small" type="link" onClick={onClear}>Clear all</Button>}
    </Flex>;
}
