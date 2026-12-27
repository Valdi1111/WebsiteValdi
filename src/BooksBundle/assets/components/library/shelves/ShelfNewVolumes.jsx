import formatReleaseDate from "@BooksBundle/components/library/shelves/releaseDate";
import { Button, Flex, Popover, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * A small button that lists some volumes of a series with their dates in a popover, which links to the series on
 * RanobeDB, where the data come from and which lists the shops
 */
function VolumesButton({ title, volumes, ranobedbId, color, style, children }) {
    return <Popover
        trigger="click"
        title={title}
        content={<Flex vertical gap={8} style={{ maxWidth: 'min(420px, 80vw)' }}>
            <Flex vertical gap={8} style={{ maxHeight: '50dvh', overflowY: 'auto' }}>
                {volumes.map(volume => <div key={volume.title}>
                    <div>{volume.title}</div>
                    <Text type="secondary" style={{ fontSize: 12 }}>{formatReleaseDate(volume.date)}</Text>
                </div>)}
            </Flex>
            <a href={`https://ranobedb.org/series/${ranobedbId}`} target="_blank" rel="noreferrer">See the series on RanobeDB</a>
        </Flex>}
    >
        <Button size="small" color={color} variant="filled" style={style}>{children}</Button>
    </Popover>;
}

/**
 * "3 new": the volumes of the series that came out in English after the last one of the shelf.
 *
 * @param {{ranobedb_id: number, new_volumes: {title: string, date: string}[]}} shelf
 */
export default function ShelfNewVolumes({ shelf }) {
    if (shelf.new_volumes.length === 0) {
        return null;
    }
    return <VolumesButton title="New volumes" volumes={shelf.new_volumes} ranobedbId={shelf.ranobedb_id} color="gold" style={{ flex: 'none' }}>
        {shelf.new_volumes.length} new
    </VolumesButton>;
}

/**
 * "Next: 12 Jan 2027, …": the first volume of the series to come. The popover lists the others too.
 *
 * @param {{ranobedb_id: number, upcoming_volumes: {title: string, date: string}[]}} shelf
 */
export function ShelfNextVolume({ shelf }) {
    const [next] = shelf.upcoming_volumes;
    if (!next) {
        return null;
    }
    // It takes the room the name of the shelf leaves, at least the one of its date
    return <VolumesButton title="Upcoming volumes" volumes={shelf.upcoming_volumes} ranobedbId={shelf.ranobedb_id} color="blue" style={{ flex: '1 1 0', minWidth: 145, maxWidth: 'max-content' }}>
        <Text ellipsis style={{ color: 'inherit' }}>Next: {formatReleaseDate(next.date)}, {next.title}</Text>
    </VolumesButton>;
}
