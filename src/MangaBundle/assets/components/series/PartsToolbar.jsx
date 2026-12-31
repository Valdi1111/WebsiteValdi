import { CardSizeSlider } from "@BooksBundle/components/library/list/useCardSize";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { formatCount } from "@CoreBundle/format-utils";
import { isMissing, isNotice } from "@MangaBundle/utils/parts";
import { AppstoreOutlined, CopyOutlined, DeleteOutlined, EyeInvisibleOutlined, MinusCircleOutlined, UnorderedListOutlined } from "@ant-design/icons";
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
 * Above the volumes and the chapters: how many, how many are missing, left out of the count and ignored (on a phone the
 * icons say which), and how they are shown. For the admins, how many are there twice: a click shows only their files, and
 * another one every part. While an admin is selecting, a button selects the missing parts, and one the parts that can be
 * the notice of a delay.
 *
 * @param {Object} props
 * @param {Object} props.series SeriesDetail
 * @param {string} props.view
 * @param {(view: string) => void} props.onView
 * @param {number} props.ignoredCount
 * @param {() => void} props.onIgnored
 * @param {number} props.doublesCount
 * @param {boolean} props.onlyDoubles only their files are shown
 * @param {() => void} props.onDoubles
 * @param {?import("@CoreBundle/components/selection/useSelection").Selection} props.selection null for who is not an admin
 */
export default function PartsToolbar({ series, view, onView, ignoredCount, onIgnored, doublesCount, onlyDoubles, onDoubles, selection }) {
    const isMobile = useIsMobile();
    const { parts, volumes_count: volumes, chapters_count: chapters } = series;
    const missing = parts.filter(isMissing).map(part => part.id);
    const uncounted = parts.filter(part => !part.counted && !isMissing(part)).length;
    const notices = parts.filter(isNotice).map(part => part.id);
    const selecting = Boolean(selection?.selecting) && !onlyDoubles && missing.length + notices.length > 0;
    // Without a mouse it would stay open over the parts after the tap
    const doublesHint = window.matchMedia('(hover: none)').matches ? null : onlyDoubles ? 'Show every part' : 'In more than one file: show only these';
    const textOf = (count, name) => (isMobile ? count.toLocaleString() : `${count.toLocaleString()} ${name}`);

    return <Flex align="center" gap={8} wrap style={{ marginBottom: isMobile ? 8 : 12 }}>
        <Typography.Text strong>
            {[volumes > 0 && formatCount(volumes, 'volume'), chapters > 0 && formatCount(chapters, 'chapter')].filter(Boolean).join(', ')}
        </Typography.Text>
        {missing.length > 0 && <Tag color="red" icon={<DeleteOutlined aria-label="Not on the disk"/>} title="Not on the disk" style={{ marginInlineEnd: 0 }}>{textOf(missing.length, 'missing')}</Tag>}
        {doublesCount > 0 && <Tooltip title={doublesHint}>
            <Button
                size="small"
                color="orange"
                variant={onlyDoubles ? 'solid' : 'filled'}
                icon={<CopyOutlined/>}
                onClick={onDoubles}
                aria-label={`${doublesCount.toLocaleString()} doubled`}
                aria-pressed={onlyDoubles}
            >
                {textOf(doublesCount, 'doubled')}
            </Button>
        </Tooltip>}
        {uncounted > 0 && <Typography.Text type="secondary" title="Left out of the count"><MinusCircleOutlined aria-label="Left out of the count"/> {textOf(uncounted, 'not counted')}</Typography.Text>}
        {ignoredCount > 0 && <Button
            size="small"
            type="text"
            icon={<EyeInvisibleOutlined/>}
            onClick={onIgnored}
            aria-label={`${ignoredCount.toLocaleString()} ignored`}
        >
            {textOf(ignoredCount, 'ignored')}
        </Button>}
        {/* On a phone they have their own line */}
        {selecting && <Flex gap={8} wrap style={isMobile ? { order: 1, flexBasis: '100%' } : undefined}>
            {missing.length > 0 && <Button size="small" onClick={() => selection.replace(missing)}>Select the missing ({missing.length.toLocaleString()})</Button>}
            {notices.length > 0 && <Tooltip title="Decimal numbers with 5 pages or less: often only the notice of a delay. They are only selected">
                <Button size="small" onClick={() => selection.replace(notices)}>Select the notices ({notices.length.toLocaleString()})</Button>
            </Tooltip>}
        </Flex>}
        <Flex align="center" gap={16} style={{ marginInlineStart: 'auto' }}>
            {!isMobile && view === COVERS && <CardSizeSlider/>}
            <Segmented options={isMobile ? ICON_VIEWS : VIEWS} value={view} onChange={onView} aria-label="View"/>
        </Flex>
    </Flex>;
}
