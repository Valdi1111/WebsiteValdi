import { Button, Flex, Popover, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * "3 new": the volumes of the series that came out in English after the last one of the shelf, listed with their dates
 * in a popover that links to the series on RanobeDB, where the data come from and which lists the shops.
 *
 * @param {{ranobedb_id: number, new_volumes: {title: string, date: string}[]}} shelf
 */
export default function ShelfNewVolumes({ shelf }) {
    return <Popover
        trigger="click"
        title="New volumes"
        content={<Flex vertical gap={8} style={{ maxWidth: 'min(420px, 80vw)' }}>
            <Flex vertical gap={8} style={{ maxHeight: '50dvh', overflowY: 'auto' }}>
                {shelf.new_volumes.map(volume => <div key={volume.title}>
                    <div>{volume.title}</div>
                    <Text type="secondary" style={{ fontSize: 12 }}>{volume.date}</Text>
                </div>)}
            </Flex>
            <a href={`https://ranobedb.org/series/${shelf.ranobedb_id}`} target="_blank" rel="noreferrer">See the series on RanobeDB</a>
        </Flex>}
    >
        <Button size="small" color="gold" variant="filled">{shelf.new_volumes.length} new</Button>
    </Popover>;
}
