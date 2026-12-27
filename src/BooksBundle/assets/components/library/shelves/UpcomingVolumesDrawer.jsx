import { useLibrary } from "@BooksBundle/components/libraries/LibrariesContext";
import formatReleaseDate from "@BooksBundle/components/library/shelves/releaseDate";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { Drawer, Empty, Flex, Typography } from "antd";
import { Link } from "react-router";
import React from "react";

const { Text } = Typography;

/**
 * "Upcoming": the volumes to come of the series of every shelf of the library, by date, each with a link to its shelf.
 *
 * @param {boolean} open
 * @param {() => void} onClose
 * @param {{title: string, date: string, shelf: {id: number, name: string}}[]} volumes
 */
export default function UpcomingVolumesDrawer({ open, onClose, volumes }) {
    const { paths } = useLibrary();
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
                {volumes.map(volume => <Flex key={`${volume.shelf.id} ${volume.title}`} gap={16} align="baseline">
                    <Text strong style={{ flex: 'none', width: 100, whiteSpace: 'nowrap' }}>{formatReleaseDate(volume.date)}</Text>
                    <div style={{ minWidth: 0 }}>
                        <div>{volume.title}</div>
                        <Link to={paths.shelf(volume.shelf.id)}>{volume.shelf.name}</Link>
                    </div>
                </Flex>)}
            </Flex>}
    </Drawer>;
}
