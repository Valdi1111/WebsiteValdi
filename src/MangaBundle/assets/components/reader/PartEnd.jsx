import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { BarButton } from "@MangaBundle/components/reader/ReaderButtons";
import { Button, Flex, Typography } from "antd";
import { Link } from "react-router";
import React from "react";

/**
 * After the last page: the next part, one tap away, and the other places to go to.
 *
 * @param {Object} part PartDetail
 * @param {() => void} onStart back to the start of the part
 */
export default function PartEnd({ part, onStart }) {
    const { paths } = useLibrary();
    return <Flex vertical align="center" gap="large" style={{ padding: 24, textAlign: 'center' }}>
        <Typography.Title level={4} style={{ margin: 0 }}>End of {part.label}</Typography.Title>
        {part.next
            ? <Link to={paths.part(part.next.id)} replace>
                <Button type="primary" size="large">Next: {part.next.label}</Button>
            </Link>
            : <Typography.Text type="secondary">There is nothing after it yet.</Typography.Text>}
        <Flex wrap justify="center" gap="small">
            {part.previous && <Link to={paths.part(part.previous.id)} replace>
                <Button>Previous: {part.previous.label}</Button>
            </Link>}
            <BarButton onClick={onStart}>Back to the start</BarButton>
            <Link to={paths.series(part.series.id)}>
                <Button>Back to the series</Button>
            </Link>
        </Flex>
    </Flex>;
}
