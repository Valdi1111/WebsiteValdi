import formatReleaseDate from "@BooksBundle/components/library/shelves/releaseDate";
import { ranobeDbUrl } from "@BooksBundle/utils/shelf";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { Button, Flex, Popover, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * @typedef {{name: string, url: string}} VolumesSource the site the data come from, and the page of the series there
 */

/**
 * @typedef {{title: string, date: string, url: ?string}} Volume `url`: the page of its series, when they are of several ones
 */

/**
 * A small button that lists some volumes with their dates in a popover. The link to the series is on each volume, or below
 * them when they are all of the same one (`source`).
 */
function VolumesButton({ title, volumes, source, color, children }) {
    const isMobile = useIsMobile();
    return <Popover
        trigger="click"
        title={title}
        content={<Flex vertical gap={8} style={{ maxWidth: 'min(420px, 80vw)' }}>
            <Flex vertical gap={8} style={{ maxHeight: '50dvh', overflowY: 'auto' }}>
                {volumes.map(volume => <div key={volume.title}>
                    <div>{volume.url ? <a href={volume.url} target="_blank" rel="noreferrer">{volume.title}</a> : volume.title}</div>
                    <Text type="secondary" style={{ fontSize: 12 }}>{formatReleaseDate(volume.date)}</Text>
                </div>)}
            </Flex>
            {source && <a href={source.url} target="_blank" rel="noreferrer">See the series on {source.name}</a>}
        </Flex>}
    >
        <Button size="small" color={color} variant="filled" style={{ flex: 'none', ...(isMobile && { fontSize: 12, height: 22, paddingInline: 6 }) }}>
            {children}
        </Button>
    </Popover>;
}

/**
 * "3 new": the volumes of a series that came out in English after the last one of the library.
 *
 * @param {Volume[]} volumes
 * @param {VolumesSource} [source]
 */
export function NewVolumes({ volumes, source }) {
    if (volumes.length === 0) {
        return null;
    }
    return <VolumesButton title="New volumes" volumes={volumes} source={source} color="gold">
        {volumes.length} new
    </VolumesButton>;
}

/**
 * "Next: 12 Jan 2027": when the next volume of a series comes out. The popover says which one, and lists the others too.
 *
 * @param {Volume[]} volumes
 * @param {VolumesSource} [source]
 */
export function NextVolume({ volumes, source }) {
    const [next] = volumes;
    if (!next) {
        return null;
    }
    return <VolumesButton title="Upcoming volumes" volumes={volumes} source={source} color="blue">
        Next: {formatReleaseDate(next.date)}
    </VolumesButton>;
}

/**
 * @param {number} id of a series
 * @returns {VolumesSource}
 */
export const ranobeDb = id => ({ name: 'RanobeDB', url: ranobeDbUrl(id) });

/**
 * The new volumes of every series of a shelf
 *
 * @param {{new_volumes: Volume[]}} shelf
 */
export default function ShelfNewVolumes({ shelf }) {
    return <NewVolumes volumes={shelf.new_volumes}/>;
}

/**
 * The first volume to come of every series of a shelf
 *
 * @param {{upcoming_volumes: Volume[]}} shelf
 */
export function ShelfNextVolume({ shelf }) {
    return <NextVolume volumes={shelf.upcoming_volumes}/>;
}
