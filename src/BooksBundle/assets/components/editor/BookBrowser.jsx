import {
    BgColorsOutlined,
    FileImageOutlined,
    FileOutlined,
    FileTextOutlined,
    FolderOutlined,
    FontSizeOutlined,
    LockOutlined,
    ProfileOutlined,
    SoundOutlined,
    VideoCameraOutlined,
    WarningOutlined,
} from "@ant-design/icons";
import "@BooksBundle/styles/editor.css";
import { Badge, Flex, Tag, Tooltip, Tree, Typography, theme } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * The virtual groups of the Book Browser, as the server gives them (EpubTreeBuilder), in display order
 */
export const GROUPS = [
    { key: "text", label: "Text", icon: <FileTextOutlined/> },
    { key: "styles", label: "Styles", icon: <BgColorsOutlined/> },
    { key: "images", label: "Images", icon: <FileImageOutlined/> },
    { key: "fonts", label: "Fonts", icon: <FontSizeOutlined/> },
    { key: "audio", label: "Audio", icon: <SoundOutlined/> },
    { key: "video", label: "Video", icon: <VideoCameraOutlined/> },
    { key: "package", label: "Package", icon: <ProfileOutlined/> },
    { key: "misc", label: "Misc", icon: <FolderOutlined/> },
];

/**
 * Last segment of a path
 */
export function baseName(path) {
    return path.split("/").pop();
}

/**
 * One file of the browser: its name, and its signs (modified, obfuscated font, not in the manifest, out of the
 * linear reading order); the full path in the tooltip.
 */
function FileTitle({ file }) {
    const { token } = theme.useToken();

    return <Tooltip title={file.path} placement="right" mouseEnterDelay={0.6}>
        <Flex gap={4} align="center" style={{ minWidth: 0 }}>
            <Text ellipsis style={{ minWidth: 0 }}>{baseName(file.path)}</Text>
            {file.modified && <Tooltip title="Changed since it was opened or last saved into the .epub">
                <Badge color={token.colorWarning}/>
            </Tooltip>}
            {file.obfuscated && <Tooltip title="Obfuscated font (META-INF/encryption.xml)"><LockOutlined/></Tooltip>}
            {!file.in_manifest && <Tooltip title="Not in the manifest: readers ignore it"><WarningOutlined style={{ color: token.colorWarning }}/></Tooltip>}
            {file.linear === false && <Tag bordered={false} style={{ marginInlineEnd: 0 }}>non-linear</Tag>}
        </Flex>
    </Tooltip>;
}

/**
 * The Book Browser, like Sigil's: the files of the book in virtual groups (Text in spine order, Styles, Images,
 * Fonts, Audio, Video, the package document and the NCX, Misc), each group with its count; a click opens the file.
 *
 * @param {Array} files the files of the editor state
 * @param {?string} selected the path of the shown file
 * @param {(file: Object) => void} onOpen
 */
export default function BookBrowser({ files, selected, onOpen }) {
    const byPath = React.useMemo(() => new Map(files.map(file => [file.path, file])), [files]);

    const treeData = React.useMemo(() => GROUPS
        .map(group => {
            const groupFiles = files.filter(file => file.group === group.key);
            return {
                key: `group:${group.key}`,
                title: <Text strong>{group.label} <Text type="secondary">({groupFiles.length})</Text></Text>,
                icon: group.icon,
                selectable: false,
                children: groupFiles.map(file => ({
                    key: file.path,
                    title: <FileTitle file={file}/>,
                    icon: file.text ? <FileTextOutlined/> : <FileOutlined/>,
                    isLeaf: true,
                })),
            };
        })
        .filter(group => group.children.length > 0), [files]);

    const [expanded, setExpanded] = React.useState(() => GROUPS.filter(group => group.key !== "misc").map(group => `group:${group.key}`));

    return <Tree
        className="book-editor-browser"
        blockNode
        showIcon
        treeData={treeData}
        expandedKeys={expanded}
        onExpand={keys => setExpanded(keys)}
        selectedKeys={selected ? [selected] : []}
        onSelect={(keys, { node }) => {
            const file = byPath.get(node.key);
            if (file) {
                onOpen(file);
            }
        }}
        style={{ padding: 8 }}
    />;
}
