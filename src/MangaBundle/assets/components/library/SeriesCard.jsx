import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import CoverCard from "@MangaBundle/components/CoverCard";
import { isMissing, ownedOf } from "@MangaBundle/utils/parts";
import { isSeriesRead, seriesProgress } from "@MangaBundle/utils/progress";
import { DeleteOutlined, HddOutlined, LinkOutlined, ReadOutlined } from "@ant-design/icons";
import { Button, Flex, Tag } from "antd";
import { Link } from "react-router";
import React from "react";

/**
 * A series in the library. The cover leads to its page, "Continue" (for a series the user is reading) to the reader. One
 * that is missing on the disk offers "Relink" and "Delete" to the admins.
 *
 * Memoized: selecting a series renders its card only.
 *
 * @param {Object} props
 * @param {Object} props.series Series
 * @param {(id: number, options: {range: boolean}) => void} props.onSelect must be stable, as the next two
 * @param {?(series: Object) => void} props.onRelink null for who is not an admin
 * @param {?(series: Object) => void} props.onRemove the same
 * @param {boolean} props.selecting
 * @param {boolean} props.selected
 */
function SeriesCard({ series, onSelect, onRelink, onRemove, selecting, selected }) {
    const { paths } = useLibrary();
    const { id, title, path, cover_url: coverUrl, continue: next, new_volumes_count: newVolumes, missing_count: missingParts } = series;
    const missing = isMissing(series);
    const owned = ownedOf(series);

    const menu = missing && onRemove ? [
        { key: 'relink', label: 'Relink', icon: <LinkOutlined/>, onClick: () => onRelink(series) },
        { key: 'delete', label: 'Delete', icon: <DeleteOutlined/>, danger: true, onClick: () => onRemove(series) },
    ] : null;

    return <CoverCard
        to={paths.series(id)}
        coverUrl={coverUrl}
        title={title}
        hint={title === path ? title : `${title} (${path})`}
        subtitle={missing ? 'Not on the disk' : <>
            {seriesProgress(series)}
            {owned && <><br/><span title={`You have ${owned.have} of ${owned.total} ${owned.noun}`}>
                <HddOutlined/> {owned.have} / {owned.total} {owned.noun}
            </span></>}
        </>}
        fraction={series.finished_count / Math.max(series.parts_count, 1)}
        read={isSeriesRead(series)}
        missing={missing}
        menu={menu}
        selecting={selecting}
        selected={selected}
        onSelect={range => onSelect(id, { range })}
    >
        {(newVolumes > 0 || (!missing && missingParts > 0)) && <Flex gap={4} wrap>
            {newVolumes > 0 && <Tag color="gold" title="Volumes that came out after the last one of this series" style={{ marginInlineEnd: 0 }}>
                {newVolumes} new
            </Tag>}
            {!missing && missingParts > 0 && <Tag color="red" icon={<DeleteOutlined/>} title="Volumes and chapters that are not on the disk any more" style={{ marginInlineEnd: 0 }}>
                {missingParts}
            </Tag>}
        </Flex>}
        {next && <Link to={paths.part(next.part_id)} title={`${next.label}, page ${next.page}`} style={{ marginTop: 6 }}>
            <Button block size="small" icon={<ReadOutlined/>}>Continue</Button>
        </Link>}
    </CoverCard>;
}

export default React.memo(SeriesCard);
