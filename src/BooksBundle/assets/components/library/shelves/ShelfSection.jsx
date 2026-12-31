import { Credit, Description, Origin, SeriesTags } from "@BooksBundle/components/library/series/SeriesOverview";
import { NewVolumes, ranobeDb } from "@BooksBundle/components/library/shelves/ShelfNewVolumes";
import { ownedOf, seriesInShelf } from "@BooksBundle/utils/shelf";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { formatCount } from "@CoreBundle/format-utils";
import { EditOutlined, LinkOutlined, MoreOutlined } from "@ant-design/icons";
import { Button, Dropdown, Flex, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * What the header of a sub-folder of a shelf says of its series, in the row it is in: its title when the folder has another
 * name, how much of it is there, its new and skipped volumes, and a few facts. Nothing for what is not known.
 *
 * @param {Object} props
 * @param {Object} props.shelf as GET /shelves/{shelf} answers it
 * @param {import("./BookGroupSections").BookGroup} props.group
 */
export function SectionFacts({ shelf, group }) {
    const { ranobedb, new_volumes: newVolumes, skipped_volumes: skipped, metadata } = group.part;
    const title = seriesInShelf(group, shelf);
    const owned = ownedOf(group.part);

    return <>
        {title && <Text
            type="secondary"
            ellipsis
            title={title}
            // It is cut before the name of the folder
            style={{ flex: '0 1000 auto', minWidth: 0, maxWidth: '100%' }}
        >
            {title}
        </Text>}
        {owned && <Text title={`You have ${owned.have} of ${owned.total} ${owned.noun}`} style={{ flexShrink: 0 }}>{owned.have} of {owned.total}</Text>}
        {ranobedb && <NewVolumes volumes={newVolumes} skipped={skipped} source={ranobeDb(ranobedb.id)}/>}
        {metadata && <SeriesTags status={metadata.status} year={metadata.year} rating={metadata.rating}/>}
    </>;
}

/**
 * What an admin does with a sub-folder of a shelf, at the end of its header
 *
 * @param {Object} props
 * @param {string} props.name of the folder
 * @param {() => void} props.onEdit
 * @param {() => void} props.onMatch
 */
export function SectionMenu({ name, onEdit, onMatch }) {
    const items = [
        { key: 'edit', label: 'Edit', icon: <EditOutlined/>, onClick: onEdit },
        { key: 'match', label: 'Match', icon: <LinkOutlined/>, onClick: onMatch },
    ];
    return <Dropdown menu={{ items }} trigger={['click']} placement="bottomRight">
        <Button type="text" size="small" icon={<MoreOutlined/>} aria-label={`More actions of ${name}`}/>
    </Dropdown>;
}

/**
 * What is below the header of a sub-folder: its description, where the data come from, and where the files do
 *
 * @param {Object} props
 * @param {Object} props.part of the group
 */
export function SectionAbout({ part }) {
    const isMobile = useIsMobile();
    const { ranobedb, original_url: originalUrl, translation_group: translationGroup, match, metadata } = part;
    if (!metadata?.description && !match && !ranobedb && !originalUrl && !translationGroup) {
        return null;
    }
    return <Flex vertical gap={4} style={{ marginBottom: 12 }}>
        {metadata?.description && <Description text={metadata.description} rows={isMobile ? 3 : 2} dense/>}
        <Flex gap="0 16px" wrap style={{ fontSize: 12 }}>
            <Credit match={match} source={ranobedb && ranobeDb(ranobedb.id)}/>
            <Origin originalUrl={originalUrl} translationGroup={translationGroup}/>
        </Flex>
    </Flex>;
}

/**
 * The end of the page of a shelf: the series that RanobeDB relates to its main one, and that no book of the shelf is of
 *
 * @param {Object} props
 * @param {{ranobedb_id: number, title: string, url: string, total: number}[]} props.series `total` is 0 without any volume
 *        in English
 */
export function OtherSeries({ series }) {
    return series.length > 0 && <div style={{ marginTop: 24 }}>
        <Text type="secondary">
            Also in this saga, not in this shelf: {series.map(({ ranobedb_id: id, title, url, total }, index) => <React.Fragment key={id}>
                {index > 0 && ', '}
                <a href={url} target="_blank" rel="noreferrer">{title}</a>
                {total > 0 && ` (${formatCount(total, 'volume')})`}
            </React.Fragment>)}
        </Text>
    </div>;
}
