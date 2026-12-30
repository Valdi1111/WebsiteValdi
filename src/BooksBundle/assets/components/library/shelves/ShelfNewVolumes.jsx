import formatReleaseDate from "@BooksBundle/components/library/shelves/releaseDate";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { Button, Flex, Popover, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * @typedef {{name: string, url: string}} VolumesSource the site the data come from, and the page of the series there
 */

/**
 * A small button that lists some volumes of a series with their dates in a popover, which links to the series on the
 * site the data come from
 */
function VolumesButton({ title, volumes, source, color, style, children }) {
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
            <a href={source.url} target="_blank" rel="noreferrer">See the series on {source.name}</a>
        </Flex>}
    >
        <Button size="small" color={color} variant="filled" style={style}>{children}</Button>
    </Popover>;
}

/**
 * "3 new": the volumes of a series that came out in English after the last one of the library.
 *
 * @param {{title: string, date: string}[]} volumes
 * @param {VolumesSource} source
 */
export function NewVolumes({ volumes, source }) {
    const isMobile = useIsMobile();
    if (volumes.length === 0) {
        return null;
    }
    return <VolumesButton title="New volumes" volumes={volumes} source={source} color="gold" style={{ flex: 'none', ...(isMobile && { fontSize: 12, height: 22, paddingInline: 6 }) }}>
        {volumes.length} new
    </VolumesButton>;
}

/**
 * "Next: 12 Jan 2027, …": the first volume of a series to come. The popover lists the others too.
 *
 * @param {{title: string, date: string}[]} volumes
 * @param {VolumesSource} source
 */
export function NextVolume({ volumes, source }) {
    const [next] = volumes;
    if (!next) {
        return null;
    }
    // It takes the room the name next to it leaves, at least the one of its date
    return <VolumesButton title="Upcoming volumes" volumes={volumes} source={source} color="blue" style={{ flex: '1 1 0', minWidth: 145, maxWidth: 'max-content' }}>
        <Text ellipsis style={{ color: 'inherit' }}>Next: {formatReleaseDate(next.date)}, {next.title}</Text>
    </VolumesButton>;
}

/** RanobeDB also lists the shops */
const ranobeDb = shelf => ({ name: 'RanobeDB', url: `https://ranobedb.org/series/${shelf.ranobedb_id}` });

/**
 * The new volumes of the series of a shelf
 *
 * @param {{ranobedb_id: number, new_volumes: {title: string, date: string}[]}} shelf
 */
export default function ShelfNewVolumes({ shelf }) {
    return <NewVolumes volumes={shelf.new_volumes} source={ranobeDb(shelf)}/>;
}

/**
 * The first volume to come of the series of a shelf
 *
 * @param {{ranobedb_id: number, upcoming_volumes: {title: string, date: string}[]}} shelf
 */
export function ShelfNextVolume({ shelf }) {
    return <NextVolume volumes={shelf.upcoming_volumes} source={ranobeDb(shelf)}/>;
}
