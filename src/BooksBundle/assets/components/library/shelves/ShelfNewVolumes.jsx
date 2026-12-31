import formatReleaseDate from "@BooksBundle/components/library/shelves/releaseDate";
import { newVolumesLabel, ranobeDbUrl } from "@BooksBundle/utils/shelf";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { Button, Flex, Popover, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * @typedef {{name: string, url: string}} VolumesSource the site the data come from, and the page of the series there
 */

/**
 * @typedef {{title: string, date: ?string, url: ?string}} Volume `date`: null when nobody says when it came out. `url`: the
 *          page of its series, when they are of several ones
 */

/**
 * A small button that lists some volumes with their dates in a popover, on hover and on the focus of the keyboard, or on a
 * tap where there is no hover: the other two would open it also at the start of a scroll with the finger on the button.
 * The link to the series is on each volume, or below them when they are all of the same one (`source`).
 *
 * @param {Object} props
 * @param {{title: string, volumes: Volume[]}[]} props.groups the ones without volumes are left out
 * @param {VolumesSource} [props.source]
 * @param {string} props.color
 * @param {React.ReactNode} props.children
 */
function VolumesButton({ groups, source, color, children }) {
    const isMobile = useIsMobile();
    return <Popover
        trigger={window.matchMedia('(hover: none)').matches ? 'click' : ['hover', 'focus']}
        // The button keeps the focus: without it the list closes, before the link that was pressed gets the click
        content={<Flex vertical gap={8} style={{ maxWidth: 'min(420px, 80vw)' }} onMouseDown={event => event.preventDefault()}>
            <Flex vertical gap={8} style={{ maxHeight: '50dvh', overflowY: 'auto' }}>
                {groups.filter(({ volumes }) => volumes.length > 0).map(({ title, volumes }) => <React.Fragment key={title}>
                    <Text strong>{title}</Text>
                    {volumes.map(volume => <div key={volume.title}>
                        <div>{volume.url ? <a href={volume.url} target="_blank" rel="noreferrer">{volume.title}</a> : volume.title}</div>
                        {volume.date !== null && <Text type="secondary" style={{ fontSize: 12 }}>{formatReleaseDate(volume.date)}</Text>}
                    </div>)}
                </React.Fragment>)}
            </Flex>
            {source && <a href={source.url} target="_blank" rel="noreferrer">See the series on {source.name}</a>}
        </Flex>}
    >
        {/* On two lines where there is no room for one, as on a narrow card of the manga */}
        <Button size="small" color={color} variant="filled" style={{
            flex: 'none', maxWidth: '100%', height: 'auto', minHeight: 24, whiteSpace: 'normal', lineHeight: 1.4,
            ...(isMobile && { fontSize: 12, minHeight: 22, paddingInline: 6 }),
        }}>
            {children}
        </Button>
    </Popover>;
}

/**
 * "3 new, 1 skipped": the volumes of a series that came out in English after the last one of the library, and the ones
 * before it that the library does not have. Nothing without any.
 *
 * @param {Volume[]} volumes
 * @param {Volume[]} skipped
 * @param {VolumesSource} [source]
 */
export function NewVolumes({ volumes, skipped, source }) {
    const label = newVolumesLabel(volumes.length, skipped.length);
    return label && <VolumesButton
        groups={[{ title: 'New volumes', volumes }, { title: 'Skipped volumes', volumes: skipped }]}
        source={source}
        color="gold"
    >
        {label}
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
    return <VolumesButton groups={[{ title: 'Upcoming volumes', volumes }]} source={source} color="blue">
        Next: {formatReleaseDate(next.date)}
    </VolumesButton>;
}

/**
 * @param {number} id of a series
 * @returns {VolumesSource}
 */
export const ranobeDb = id => ({ name: 'RanobeDB', url: ranobeDbUrl(id) });

/**
 * The new and the skipped volumes of every series of a shelf
 *
 * @param {{new_volumes: Volume[], skipped_volumes: Volume[]}} shelf also a row of the index, whose volumes have no `url`
 */
export default function ShelfNewVolumes({ shelf }) {
    return <NewVolumes volumes={shelf.new_volumes} skipped={shelf.skipped_volumes}/>;
}

/**
 * The first volume to come of every series of a shelf
 *
 * @param {{upcoming_volumes: Volume[]}} shelf
 */
export function ShelfNextVolume({ shelf }) {
    return <NextVolume volumes={shelf.upcoming_volumes}/>;
}
