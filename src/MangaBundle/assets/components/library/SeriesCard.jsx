import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import CoverCard from "@MangaBundle/components/CoverCard";
import { isSeriesRead, seriesProgress } from "@MangaBundle/utils/progress";
import { ReadOutlined } from "@ant-design/icons";
import { Button, Tag } from "antd";
import { Link } from "react-router";
import React from "react";

/**
 * A series in the library. The cover leads to its page, "Continue" (for a series the user is reading) to the reader.
 *
 * @param {Object} series Series
 */
function SeriesCard({ series }) {
    const { paths } = useLibrary();
    const { id, title, path, cover_url: coverUrl, continue: next, new_volumes_count: newVolumes } = series;

    return <CoverCard
        to={paths.series(id)}
        coverUrl={coverUrl}
        title={title}
        hint={title === path ? title : `${title} (${path})`}
        subtitle={seriesProgress(series)}
        fraction={series.finished_count / Math.max(series.parts_count, 1)}
        read={isSeriesRead(series)}
    >
        {newVolumes > 0 && <div>
            <Tag color="gold" title="Volumes that came out after the last one of this series" style={{ marginInlineEnd: 0 }}>{newVolumes} new</Tag>
        </div>}
        {next && <Link to={paths.part(next.part_id)} title={`${next.label}, page ${next.page}`} style={{ marginTop: 6 }}>
            <Button block size="small" icon={<ReadOutlined/>}>Continue</Button>
        </Link>}
    </CoverCard>;
}

export default React.memo(SeriesCard);
