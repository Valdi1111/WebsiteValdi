import ItemCover from "@BooksBundle/components/library/item/ItemCover";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { hasMetadata, readable, siteOf } from "@CoreBundle/components/metadata/metadata";
import { formatDateFromIso } from "@CoreBundle/format-utils";
import { LinkOutlined, ReadOutlined, StarFilled } from "@ant-design/icons";
import { Button, Flex, Progress, Tag, Typography } from "antd";
import { Link } from "react-router";
import React from "react";

const { Text, Paragraph } = Typography;

function People({ label, names }) {
    return names.length > 0 && <div><Text type="secondary">{label}</Text> {names.join(', ')}</div>;
}

const SiteLink = ({ name, url }) => <a href={url} target="_blank" rel="noreferrer">{name}</a>;

/**
 * Where the data come from: MangaBaka asks for this credit. Then the pages of the series on the other sites.
 */
export function Credit({ match, source }) {
    const links = match?.links ?? [];
    return (match || source) && <Text type="secondary" style={{ fontSize: 12 }}>
        Data from {match && <><SiteLink name="MangaBaka" url={match.url}/> and its sources</>}
        {match && source && ', and from '}
        {source && <SiteLink {...source}/>}
        {links.map((link, index) => <React.Fragment key={link.name}>{index === 0 ? '. Also on ' : ', '}<SiteLink {...link}/></React.Fragment>)}
    </Text>;
}

/**
 * Where the files come from and who translated them, as an admin wrote it
 */
export function Origin({ originalUrl, translationGroup }) {
    return <>
        {originalUrl && <Text type="secondary">
            Taken from <a href={originalUrl} target="_blank" rel="noreferrer">{siteOf(originalUrl)}</a>
        </Text>}
        {translationGroup && <Text type="secondary">Translated by {translationGroup}</Text>}
    </>;
}

/**
 * The facts of a series that take a word, as tags
 */
export function SeriesTags({ type, status, year, content_rating: contentRating, licensed, rating }) {
    return <>
        {[type, status].filter(name => name && name !== 'unknown').map(name => <Tag key={name} style={{ marginInlineEnd: 0 }}>{readable(name)}</Tag>)}
        {year > 0 && <Tag style={{ marginInlineEnd: 0 }}>{year}</Tag>}
        {contentRating && <Tag style={{ marginInlineEnd: 0 }}>{readable(contentRating)}</Tag>}
        {licensed && <Tag style={{ marginInlineEnd: 0 }}>Licensed in English</Tag>}
        {rating > 0 && <Tag icon={<StarFilled/>} color="gold" title="Rating, out of 100" style={{ marginInlineEnd: 0 }}>{Math.round(rating)}</Tag>}
    </>;
}

/**
 * The first lines of a description, with "more"
 *
 * @param {Object} props
 * @param {string} props.text
 * @param {number} props.rows
 * @param {boolean} [props.dense] the paragraphs follow each other until "more": an empty line would take one of the few rows
 */
export function Description({ text, rows, dense = false }) {
    const [expanded, setExpanded] = React.useState(false);

    return <Paragraph
        // Another text is measured again
        key={text}
        ellipsis={{
            rows, expandable: 'collapsible', symbol: isExpanded => (isExpanded ? 'less' : 'more'),
            expanded, onExpand: (event, info) => setExpanded(info.expanded),
        }}
        style={{ whiteSpace: dense && !expanded ? 'normal' : 'pre-line', marginBottom: 0 }}
    >
        {text}
    </Paragraph>;
}

/**
 * What is known of the series
 */
function Details({ metadata, match, source, artistsLabel }) {
    const { authors, artists, genres } = metadata;

    return <Flex vertical gap={8} align="flex-start">
        <Flex gap={4} wrap><SeriesTags {...metadata}/></Flex>
        <People label="Authors" names={authors}/>
        <People label={artistsLabel} names={artists}/>
        {genres.length > 0 && <Text type="secondary">{genres.join(', ')}</Text>}
        <Credit match={match} source={source}/>
    </Flex>;
}

/**
 * The top of the page of a series, on its whole width: the cover, where to go on reading, the description and the
 * details, side by side as long as there is room, one below the other on a phone. Without metadata only the first two
 * are there, and an admin gets "Match", also when only the status is known.
 *
 * @param {Object} props
 * @param {string} props.title
 * @param {?string} props.coverUrl
 * @param {string} props.progress "12 / 40 chapters read"
 * @param {number} props.read
 * @param {number} props.total
 * @param {?{have: number, total: number, noun: string}} props.owned how much of the series is there, when it is known
 * @param {?string} props.lastRead
 * @param {React.ReactNode} [props.releases]
 * @param {?string} props.originalUrl
 * @param {?string} props.translationGroup
 * @param {?{to: string, label: string, note: string}} props.action the main button, with what it opens below it
 * @param {?Object} props.metadata
 * @param {?{url: string, links: {name: string, url: string}[]}} props.match its page on MangaBaka, and on the other sites
 * @param {?{name: string, url: string}} [props.source] another site that some of the data come from
 * @param {string} [props.artistsLabel]
 * @param {?() => void} props.onMatch null for who is not an admin
 */
export default function SeriesOverview({
    title, coverUrl, progress, read, total, owned, lastRead, releases, originalUrl, translationGroup, action, metadata, match,
    source, artistsLabel = 'Artists', onMatch,
}) {
    const isMobile = useIsMobile();
    const described = hasMetadata(metadata);
    // The status of a shelf comes from RanobeDB, also without a match
    const unmatched = !match && !hasMetadata(metadata && { ...metadata, status: null });

    return <Flex gap={isMobile ? 12 : '16px 32px'} wrap style={{ marginBottom: isMobile ? 12 : 24 }}>
        <div className="books-card-cover" style={{ width: isMobile ? 110 : 180, flexShrink: 0, alignSelf: 'flex-start' }}>
            <ItemCover coverUrl={coverUrl} title={title}/>
        </div>
        <Flex vertical gap="small" justify={described ? 'flex-start' : 'center'} align="flex-start" style={{ flex: isMobile ? '1 1 0' : '1 1 260px', minWidth: 0, maxWidth: isMobile ? undefined : 400 }}>
            <Text>{progress}</Text>
            <Progress percent={Math.floor(read / Math.max(total, 1) * 100)} size="small" style={{ margin: 0 }} aria-label="Read"/>
            {owned && <Text>You have {owned.have} of {owned.total} {owned.noun}</Text>}
            {lastRead && <Text type="secondary">Last read on {formatDateFromIso(lastRead)}</Text>}
            {releases}
            <Origin originalUrl={originalUrl} translationGroup={translationGroup}/>
            {action && <Link to={action.to} style={{ marginTop: 8, maxWidth: '100%' }}>
                <Button type="primary" size="large" icon={<ReadOutlined/>}>{action.label}</Button>
            </Link>}
            {action && <Text type="secondary" ellipsis style={{ maxWidth: '100%' }}>{action.note}</Text>}
            {(!described || unmatched) && onMatch && <Flex align="center" gap={8} wrap>
                <Text type="secondary">{match ? 'MangaBaka has no data on it' : 'Not matched with MangaBaka'}</Text>
                <Button size="small" icon={<LinkOutlined/>} onClick={onMatch}>Match</Button>
            </Flex>}
            {!described && <Credit match={match} source={source}/>}
        </Flex>
        {described && metadata.description && <div style={{ flex: isMobile ? '1 1 100%' : '4 1 420px', minWidth: 0 }}>
            <Description text={metadata.description} rows={isMobile ? 4 : 9}/>
        </div>}
        {described && <div style={{ flex: isMobile ? '1 1 100%' : '1 1 260px', minWidth: 0 }}>
            <Details metadata={metadata} match={match} source={source} artistsLabel={artistsLabel}/>
        </div>}
    </Flex>;
}
