import formatReleaseDate from "@BooksBundle/components/library/shelves/releaseDate";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { Drawer, Empty, Flex, Typography } from "antd";
import { Link } from "react-router";
import React from "react";

const { Text } = Typography;

/**
 * "Upcoming": the volumes to come of every series of a library, by date, each with a link to its shelf, or to its series
 * on the site of the manga.
 *
 * @template {{title: string, date: string}} T
 * @param {boolean} open
 * @param {() => void} onClose
 * @param {T[]} volumes
 * @param {(volume: T) => {to: string, name: string}} linkOf
 * @param {React.ReactNode} [note] under the volumes
 */
export default function UpcomingVolumesDrawer({ open, onClose, volumes, linkOf, note }) {
    const { isMobile, size, resizable } = useDrawerSize("min(720px, 95vw)");

    return <Drawer
        open={open}
        title="Upcoming volumes"
        placement="right"
        size={size}
        resizable={resizable}
        destroyOnHidden
        onClose={onClose}
        styles={{ body: { padding: isMobile ? 12 : 24 } }}
    >
        {volumes.length === 0
            ? <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="No volume with a date to come"/>
            : <Flex vertical gap={16}>
                {volumes.map(volume => {
                    const { to, name } = linkOf(volume);
                    return <Flex key={`${to} ${volume.title}`} gap={16} align="baseline">
                        <Text strong style={{ flex: 'none', width: 100, whiteSpace: 'nowrap' }}>{formatReleaseDate(volume.date)}</Text>
                        <div style={{ minWidth: 0 }}>
                            <div>{volume.title}</div>
                            <Link to={to}>{name}</Link>
                        </div>
                    </Flex>;
                })}
                {note}
            </Flex>}
    </Drawer>;
}
