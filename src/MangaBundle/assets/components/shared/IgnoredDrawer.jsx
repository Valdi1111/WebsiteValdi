import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import { UndoOutlined } from "@ant-design/icons";
import { Alert, Button, Drawer, Empty, Flex, Skeleton, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * What is ignored, with the rule that hides it, and "Restore"
 *
 * @param {Object} props
 * @param {string} props.title
 * @param {boolean} props.open
 * @param {() => void} props.onClose
 * @param {Object} props.ignored see useIgnored
 * @param {() => void} props.onRestored the page and the list are to be loaded again
 */
export default function IgnoredDrawer({ title, open, onClose, ignored, onRestored }) {
    const api = useBackendApi();
    const { size, resizable } = useDrawerSize("min(720px, 95vw)");
    const [restoring, setRestoring] = React.useState(null);
    const { items, error } = ignored;

    const restore = ({ path, name }) => {
        setRestoring(path);
        api.withLoadingMessage({
            key: 'manga-restore',
            loadingContent: `Restoring ${name}...`,
            successContent: `${name} restored`,
        }).restore([path]).then(onRestored, () => {}).finally(() => setRestoring(null));
    };

    let content;
    if (error) {
        content = <Alert type="error" showIcon title="The list could not be loaded" description={error}/>;
    } else if (items === null) {
        content = <Skeleton active/>;
    } else if (items.length === 0) {
        content = <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Nothing is ignored"/>;
    } else {
        content = <Flex vertical gap={16}>
            <Text type="secondary">
                Hidden by the rules of the .mangaignore files on the disk. What the site has never read shows after the next scan.
            </Text>
            {items.map(item => <Flex key={item.path} gap={12} align="center" justify="space-between">
                <div style={{ minWidth: 0, overflowWrap: 'anywhere' }}>
                    <Text strong>{item.name}</Text>
                    {item.path !== item.name && <div>{item.path}</div>}
                    <Text type="secondary" style={{ fontSize: 12 }}>
                        {item.rule === null ? 'The whole folder, by the empty file ' : <>By <Text code>{item.rule}</Text> in </>}{item.file}
                    </Text>
                </div>
                <Button
                    icon={<UndoOutlined/>}
                    loading={restoring === item.path}
                    disabled={restoring !== null}
                    onClick={() => restore(item)}
                    aria-label={`Restore ${item.name}`}
                >
                    Restore
                </Button>
            </Flex>)}
        </Flex>;
    }

    return <Drawer open={open} title={title} placement="right" size={size} resizable={resizable} destroyOnHidden onClose={onClose}>
        {content}
    </Drawer>;
}
