import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import usePageGap from "@CoreBundle/components/layout/usePageGap";
import { CardSizeSlider } from "@BooksBundle/components/library/list/useCardSize";
import { FilterOutlined, SortAscendingOutlined, SortDescendingOutlined } from "@ant-design/icons";
import { Badge, Button, Flex, Popover, Select, Tag, Tooltip, Typography } from "antd";
import React from "react";

/**
 * The sort of a list and its direction, for ListControls.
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
            // On a phone it is in the panel of ListControls
            style={isMobile ? { flex: 1, minWidth: 0 } : { width: 160 }}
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
 * A control of the panel of ListControls, with its name above it
 */
export function FilterField({ label, children }) {
    return <div>
        <Typography.Text type="secondary" style={{ fontSize: 12 }}>{label}</Typography.Text>
        {children}
    </div>;
}

/**
 * The controls of a list after its search, in the toolbars of the books and of the manga: the main one (the sort), the
 * "Filters" button with the number of the ones in use, and the size of the covers. On a phone they would take a row of
 * their own, and are used now and then: one button next to the search opens all of them.
 *
 * @param {React.ReactNode} main
 * @param {string} [mainLabel] its name in the panel of the phone
 * @param {React.ReactNode} [children] a FilterField for each filter
 * @param {number} [count] of the filters in use
 * @param {number} [width] of the filters, when the screen has room for it
 * @param {boolean} [coverSize] the list is a grid of covers
 */
export function ListControls({ main, mainLabel = 'Sort by', children = null, count = 0, width = 300, coverSize = false }) {
    const isMobile = useIsMobile();

    const panel = <Flex vertical gap={12} style={{
        width: isMobile ? `min(${width}px, 100vw - 40px)` : width,
        // Below the toolbar: with many filters it is higher than a small screen
        maxHeight: 'calc(100dvh - 230px)',
        overflowY: 'auto',
        // Room for the outline of the control in use, which the scroll would cut
        padding: 4,
        margin: -4,
    }}>
        {isMobile && <FilterField label={mainLabel}>{main}</FilterField>}
        {children}
        {isMobile && coverSize && <FilterField label="Cover size"><CardSizeSlider width="100%"/></FilterField>}
    </Flex>;

    return <>
        {!isMobile && main}
        {(isMobile || children) && <Popover trigger="click" placement="bottomRight" title={isMobile ? null : 'Filters'} content={panel}>
            <Badge count={count} size="small">
                <Button icon={<FilterOutlined/>} aria-label={isMobile ? 'Sort and filters' : undefined}>{isMobile ? null : 'Filters'}</Button>
            </Badge>
        </Popover>}
        {!isMobile && coverSize && <div style={{ marginLeft: 'auto' }}><CardSizeSlider/></div>}
    </>;
}

/**
 * The search and the filters in use, below the toolbar: each one can be removed, or all of them.
 *
 * @param {{key: string, label: string, left?: string}[]} filters `left`: the value that stays, when only a part of it goes
 * @param {(key: string, left: string) => void} onRemove
 * @param {() => void} onClear
 */
export function ActiveFilters({ filters, onRemove, onClear }) {
    const gap = usePageGap(12);
    if (filters.length === 0) {
        return null;
    }
    return <Flex gap={6} wrap style={{ marginBottom: gap }}>
        {filters.map(({ key, label, left = '' }) => <Tag key={label} closable onClose={() => onRemove(key, left)}>{label}</Tag>)}
        {filters.length > 1 && <Button size="small" type="link" onClick={onClear}>Clear all</Button>}
    </Flex>;
}
