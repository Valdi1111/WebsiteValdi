import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { Button, Flex, Typography } from "antd";
import { Link } from "react-router";
import React from "react";

/**
 * After the last page: the next part, one tap away.
 *
 * @param {Object} part PartDetail
 */
export default function PartEnd({ part }) {
    const { paths } = useLibrary();
    return <Flex vertical align="center" gap="large" style={{ padding: 24, textAlign: 'center' }}>
        <Typography.Title level={4} style={{ margin: 0 }}>End of {part.label}</Typography.Title>
        {part.next
            ? <Link to={paths.part(part.next.id)} replace>
                <Button type="primary" size="large">Next: {part.next.label}</Button>
            </Link>
            : <Typography.Text type="secondary">There is nothing after it yet.</Typography.Text>}
        <Link to={paths.series(part.series.id)}>
            <Button>Back to the series</Button>
        </Link>
    </Flex>;
}
