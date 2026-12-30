import { CardSizeSlider } from "@BooksBundle/components/library/list/useCardSize";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { formatCount } from "@CoreBundle/format-utils";
import { isMissing, isNotice } from "@MangaBundle/utils/parts";
import { AppstoreOutlined, DeleteOutlined, EyeInvisibleOutlined, UnorderedListOutlined } from "@ant-design/icons";
import { Button, Flex, Segmented, Tag, Tooltip, Typography } from "antd";
import React from "react";

export const COVERS = 'covers';
export const LIST = 'list';

const VIEWS = [
    { value: COVERS, label: 'Covers', icon: <AppstoreOutlined/> },
    { value: LIST, label: 'List', icon: <UnorderedListOutlined/> },
];
/** On a phone: the text is only a name for the screen readers */
const ICON_VIEWS = VIEWS.map(({ value, label, icon }) => ({ value, title: label, icon: React.cloneElement(icon, { 'aria-label': label }) }));

/**
 * Above the volumes and the chapters: how many, how many are missing and ignored, and how they are shown. While an admin
 * is selecting, a button selects the parts that can be the notice of a delay.
 *
 * @param {Object} props
 * @param {Object} props.series SeriesDetail
 * @param {string} props.view
 * @param {(view: string) => void} props.onView
 * @param {number} props.ignoredCount
 * @param {() => void} props.onIgnored
 * @param {?import("@CoreBundle/components/selection/useSelection").Selection} props.selection null for who is not an admin
 */
export default function PartsToolbar({ series, view, onView, ignoredCount, onIgnored, selection }) {
    const isMobile = useIsMobile();
    const { parts, volumes_count: volumes, chapters_count: chapters } = series;
    const missing = parts.filter(isMissing).length;
    const notices = selection?.selecting ? parts.filter(isNotice).map(part => part.id) : [];

    return <Flex align="center" gap={8} wrap style={{ marginBottom: isMobile ? 8 : 12 }}>
        <Typography.Text strong>
            {[volumes > 0 && formatCount(volumes, 'volume'), chapters > 0 && formatCount(chapters, 'chapter')].filter(Boolean).join(', ')}
        </Typography.Text>
        {missing > 0 && <Tag color="red" icon={<DeleteOutlined/>} style={{ marginInlineEnd: 0 }}>{missing.toLocaleString()} missing</Tag>}
        {ignoredCount > 0 && <Button size="small" type="text" icon={<EyeInvisibleOutlined/>} onClick={onIgnored}>
            {ignoredCount.toLocaleString()} ignored
        </Button>}
        {notices.length > 0 && <Tooltip title="Decimal numbers with 5 pages or less: often only the notice of a delay. They are only selected">
            <Button size="small" onClick={() => selection.replace(notices)}>Select the notices ({notices.length.toLocaleString()})</Button>
        </Tooltip>}
        <Flex align="center" gap={16} style={{ marginInlineStart: 'auto' }}>
            {!isMobile && view === COVERS && <CardSizeSlider/>}
            <Segmented options={isMobile ? ICON_VIEWS : VIEWS} value={view} onChange={onView} aria-label="View"/>
        </Flex>
    </Flex>;
}
