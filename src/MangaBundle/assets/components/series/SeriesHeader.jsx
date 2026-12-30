import ItemCover from "@BooksBundle/components/library/item/ItemCover";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { formatDateFromIso } from "@CoreBundle/format-utils";
import { LastKnownVolume } from "@MangaBundle/components/series/SeriesReleases";
import { hasMetadata, readable, siteOf } from "@MangaBundle/utils/metadata";
import { isReadable, ownedOf } from "@MangaBundle/utils/parts";
import { seriesProgress } from "@MangaBundle/utils/progress";
import { LinkOutlined, ReadOutlined, StarFilled } from "@ant-design/icons";
import { Button, Flex, Progress, Tag, Typography } from "antd";
import { Link } from "react-router";
import React from "react";

const { Text, Paragraph } = Typography;

/**
 * Where the main button of a series leads: on with the part being read, or to the first one.
 *
 * @param {Object} series SeriesDetail
 * @returns {?{partId: number, label: string, note: ?string}} null when no part can be read
 */
function mainAction({ continue: next, last_read: lastRead, parts }) {
    if (next) {
        const { part_id: partId, label, page } = next;
        return { partId, label: lastRead ? 'Continue' : 'Start reading', note: page > 1 ? `${label}, page ${page}` : label };
    }
    const first = parts.find(isReadable);
    return first ? { partId: first.id, label: lastRead ? 'Read again' : 'Start reading', note: first.label } : null;
}

function People({ label, names }) {
    return names.length > 0 && <div><Text type="secondary">{label}</Text> {names.join(', ')}</div>;
}

/**
 * What is known of the series, with the credit MangaBaka asks for
 */
function Details({ metadata, match }) {
    const { authors, artists, genres, status, year, type, rating } = metadata;

    return <Flex vertical gap={8} align="flex-start">
        <Flex gap={4} wrap>
            {[type, status].filter(name => name && name !== 'unknown').map(name => <Tag key={name} style={{ marginInlineEnd: 0 }}>{readable(name)}</Tag>)}
            {year > 0 && <Tag style={{ marginInlineEnd: 0 }}>{year}</Tag>}
            {rating > 0 && <Tag icon={<StarFilled/>} color="gold" title="Rating, out of 100" style={{ marginInlineEnd: 0 }}>{Math.round(rating)}</Tag>}
        </Flex>
        <People label="Authors" names={authors}/>
        <People label="Artists" names={artists}/>
        {genres.length > 0 && <Text type="secondary">{genres.join(', ')}</Text>}
        {match && <Text type="secondary" style={{ fontSize: 12 }}>
            Data from <a href={match.url} target="_blank" rel="noreferrer">MangaBaka</a> and its sources
        </Text>}
    </Flex>;
}

/**
 * The top of the page of a series, on its whole width: the cover, where to go on reading, the description and the
 * details, side by side as long as there is room, one below the other on a phone. Without metadata only the first two
 * are there, and an admin gets "Match".
 *
 * @param {Object} props
 * @param {Object} props.series SeriesDetail
 * @param {?() => void} props.onMatch null for who is not an admin
 */
export default function SeriesHeader({ series, onMatch }) {
    const { paths } = useLibrary();
    const isMobile = useIsMobile();
    const action = mainAction(series);
    const owned = ownedOf(series);
    const { metadata, match, releases, original_url: originalUrl, translation_group: translationGroup } = series;
    const described = hasMetadata(metadata);

    return <Flex gap={isMobile ? 12 : '16px 32px'} wrap style={{ marginBottom: isMobile ? 12 : 24 }}>
        <div className="books-card-cover" style={{ width: isMobile ? 110 : 180, flexShrink: 0, alignSelf: 'flex-start' }}>
            <ItemCover coverUrl={series.cover_url} title={series.title}/>
        </div>
        <Flex vertical gap="small" justify={described ? 'flex-start' : 'center'} align="flex-start" style={{ flex: isMobile ? '1 1 0' : '1 1 260px', minWidth: 0, maxWidth: isMobile ? undefined : 400 }}>
            <Text>{seriesProgress(series)}{series.finished_count > 0 && ' read'}</Text>
            <Progress
                percent={Math.floor(series.finished_count / Math.max(series.parts_count, 1) * 100)}
                size="small"
                style={{ margin: 0 }}
                aria-label="Read"
            />
            {owned && <Text>You have {owned.have} of {owned.total} {owned.noun}</Text>}
            {series.last_read && <Text type="secondary">Last read on {formatDateFromIso(series.last_read)}</Text>}
            {releases && <LastKnownVolume releases={releases}/>}
            {originalUrl && <Text type="secondary">
                Taken from <a href={originalUrl} target="_blank" rel="noreferrer">{siteOf(originalUrl)}</a>
            </Text>}
            {translationGroup && <Text type="secondary">Translated by {translationGroup}</Text>}
            {action && <Link to={paths.part(action.partId)} style={{ marginTop: 8, maxWidth: '100%' }}>
                <Button type="primary" size="large" icon={<ReadOutlined/>}>{action.label}</Button>
            </Link>}
            {action && <Text type="secondary" ellipsis style={{ maxWidth: '100%' }}>{action.note}</Text>}
            {!described && onMatch && <Flex align="center" gap={8} wrap>
                <Text type="secondary">{match ? 'MangaBaka has no data on it' : 'Not matched with MangaBaka'}</Text>
                <Button size="small" icon={<LinkOutlined/>} onClick={onMatch}>Match</Button>
            </Flex>}
        </Flex>
        {described && metadata.description && <div style={{ flex: isMobile ? '1 1 100%' : '4 1 420px', minWidth: 0 }}>
            <Paragraph
                // Another text is measured again
                key={metadata.description}
                ellipsis={{ rows: isMobile ? 4 : 9, expandable: 'collapsible', symbol: expanded => (expanded ? 'less' : 'more') }}
                style={{ whiteSpace: 'pre-line', marginBottom: 0 }}
            >
                {metadata.description}
            </Paragraph>
        </div>}
        {described && <div style={{ flex: isMobile ? '1 1 100%' : '1 1 260px', minWidth: 0 }}>
            <Details metadata={metadata} match={match}/>
        </div>}
    </Flex>;
}
