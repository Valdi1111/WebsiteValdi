import { useEditor } from "@BooksBundle/components/editor/EditorContext";
import { cannotDelete, cannotRename, spineOf, useFileOperations } from "@BooksBundle/components/editor/FileOperations";
import { isMergeablePage, useSplitMerge } from "@BooksBundle/components/editor/SplitMerge";
import {
    ArrowDownOutlined,
    ArrowUpOutlined,
    BgColorsOutlined,
    CheckSquareOutlined,
    DeleteOutlined,
    EditOutlined,
    FileAddOutlined,
    FileImageOutlined,
    FileOutlined,
    FileTextOutlined,
    FolderOutlined,
    FontSizeOutlined,
    MergeCellsOutlined,
    LockOutlined,
    MinusCircleOutlined,
    MoreOutlined,
    PictureOutlined,
    PlusCircleOutlined,
    ProfileOutlined,
    SoundOutlined,
    SwapOutlined,
    UploadOutlined,
    VideoCameraOutlined,
    WarningOutlined,
} from "@ant-design/icons";
import "@BooksBundle/styles/editor.css";
import { Badge, Button, Dropdown, Flex, Grid, Tag, Tooltip, Tree, Typography, theme } from "antd";
import React from "react";

const { Text } = Typography;
const { useBreakpoint } = Grid;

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
 * One file of the browser: its name, and its signs (changed, added, renamed, cover, obfuscated font, not in the
 * manifest, out of the linear reading order); the full path in the tooltip. With menu, a ⋮ button opens it (phones,
 * where there is no right click).
 */
function FileTitle({ file, menu }) {
    const { token } = theme.useToken();

    return <Tooltip title={file.path} placement="right" mouseEnterDelay={0.6}>
        <Flex gap={4} align="center" style={{ minWidth: 0 }}>
            <Text ellipsis style={{ minWidth: 0 }}>{baseName(file.path)}</Text>
            {file.modified && <Tooltip title="Changed since it was opened or last saved into the .epub">
                <Badge color={token.colorWarning}/>
            </Tooltip>}
            {file.added && <Tag color="green" variant="filled" style={{ marginInlineEnd: 0 }}>new</Tag>}
            {file.original && <Tooltip title={`Renamed from ${file.original}`}>
                <Tag color="blue" variant="filled" style={{ marginInlineEnd: 0 }}>renamed</Tag>
            </Tooltip>}
            {file.cover && <Tooltip title="The cover of the book"><PictureOutlined/></Tooltip>}
            {file.obfuscated && <Tooltip title="Obfuscated font (META-INF/encryption.xml)"><LockOutlined/></Tooltip>}
            {!file.in_manifest && <Tooltip title="Not in the manifest: readers ignore it"><WarningOutlined style={{ color: token.colorWarning }}/></Tooltip>}
            {file.linear === false && <Tag variant="filled" style={{ marginInlineEnd: 0 }}>non-linear</Tag>}
            {menu && <Dropdown trigger={["click"]} menu={menu}>
                <Button
                    type="text"
                    size="small"
                    icon={<MoreOutlined/>}
                    aria-label={`Actions on ${baseName(file.path)}`}
                    style={{ marginInlineStart: "auto" }}
                    onClick={event => event.stopPropagation()}
                />
            </Dropdown>}
        </Flex>
    </Tooltip>;
}

/**
 * The Book Browser, like Sigil's: the files of the book in virtual groups (Text in spine order, Styles, Images,
 * Fonts, Audio, Video, the package document and the NCX, Misc), each group with its count; a click opens the file.
 *
 * The file operations (README §6.10, FileOperations.jsx):
 * - a toolbar: "Add files…", "New XHTML file", and "Select" for deleting several files at once (check boxes), or
 *   merging the pages checked ("Merge…", README §6.18, SplitMerge.jsx);
 * - a menu per file (right click; the ⋮ button on phones): Rename / Move, Delete, Set as cover (images), and for the
 *   pages: add to or remove from the spine, linear or not, move up or down;
 * - the pages of the spine are dragged to another place of the Text group to change the reading order;
 * - the files deleted since the last save are listed under the tree.
 *
 * @param {Array} files the files of the editor state
 * @param {?string} selected the path of the shown file
 * @param {(file: Object) => void} onOpen
 * @param {?() => void} [onSuggestToc] opens the table of contents tool, suggested after a merge
 */
export default function BookBrowser({ files, selected, onOpen, onSuggestToc }) {
    const { state } = useEditor();
    const screens = useBreakpoint();
    const isSmall = !screens.md;
    const { actions: operations, element: dialogs } = useFileOperations({ selected, onOpen });
    const { merge, element: mergeDialogs } = useSplitMerge({ onSuggestToc });
    const [selecting, setSelecting] = React.useState(false);
    const [checked, setChecked] = React.useState([]);

    const byPath = React.useMemo(() => new Map(files.map(file => [file.path, file])), [files]);
    const spine = React.useMemo(() => spineOf(files), [files]);

    // The spine with one change, as PUT …/spine wants it
    const changeSpine = React.useCallback(change => operations.setSpine(
        change(spine.map(file => ({ path: file.path, linear: file.linear !== false }))),
    ), [operations, spine]);

    const menuOf = React.useCallback(file => {
        const inSpine = file.spine_index !== null && file.spine_index !== undefined;
        const index = spine.findIndex(item => item.path === file.path);
        const isPage = file.in_manifest && (file.media_type === "application/xhtml+xml" || file.media_type === "text/html" || file.media_type === "image/svg+xml");
        const items = [
            { key: "open", label: "Open", icon: <FileOutlined/>, onClick: () => onOpen(file) },
            !cannotRename(state, file) && { key: "rename", label: "Rename / Move…", icon: <EditOutlined/>, onClick: () => operations.rename(file) },
            file.in_manifest && file.media_type.startsWith("image/") && !file.cover && { key: "cover", label: "Set as cover", icon: <PictureOutlined/>, onClick: () => operations.setCover(file.path) },
            isPage && inSpine && { type: "divider" },
            isPage && inSpine && index > 0 && { key: "up", label: "Move up in the spine", icon: <ArrowUpOutlined/>, onClick: () => changeSpine(list => {
                [list[index - 1], list[index]] = [list[index], list[index - 1]];
                return list;
            }) },
            isPage && inSpine && index < spine.length - 1 && { key: "down", label: "Move down in the spine", icon: <ArrowDownOutlined/>, onClick: () => changeSpine(list => {
                [list[index], list[index + 1]] = [list[index + 1], list[index]];
                return list;
            }) },
            isPage && inSpine && { key: "linear", label: file.linear === false ? "Make linear" : "Make non-linear", icon: <SwapOutlined/>, onClick: () => changeSpine(list => list.map(item => item.path === file.path ? { ...item, linear: file.linear === false } : item)) },
            isPage && inSpine && spine.length > 1 && { key: "unspine", label: "Remove from the spine", icon: <MinusCircleOutlined/>, onClick: () => changeSpine(list => list.filter(item => item.path !== file.path)) },
            isPage && !inSpine && { key: "spine", label: "Add to the spine", icon: <PlusCircleOutlined/>, onClick: () => changeSpine(list => [...list, { path: file.path, linear: true }]) },
            !cannotDelete(state, file) && { type: "divider" },
            !cannotDelete(state, file) && { key: "delete", label: "Delete…", icon: <DeleteOutlined/>, danger: true, onClick: () => operations.remove([file.path]) },
        ].filter(Boolean);
        // The menu items take their action; antd wants it on the menu
        return {
            items: items.map(({ onClick, ...item }) => item),
            onClick: ({ key, domEvent }) => {
                domEvent.stopPropagation();
                items.find(item => item.key === key)?.onClick?.();
            },
        };
    }, [state, spine, operations, changeSpine, onOpen]);

    const treeData = React.useMemo(() => GROUPS
        .map(group => {
            const groupFiles = files.filter(file => file.group === group.key);
            return {
                key: `group:${group.key}`,
                title: <Text strong>{group.label} <Text type="secondary">({groupFiles.length})</Text></Text>,
                icon: group.icon,
                selectable: false,
                checkable: groupFiles.some(file => !cannotDelete(state, file)),
                children: groupFiles.map(file => ({
                    key: file.path,
                    title: isSmall
                        ? <FileTitle file={file} menu={menuOf(file)}/>
                        : <Dropdown trigger={["contextMenu"]} menu={menuOf(file)}><div><FileTitle file={file}/></div></Dropdown>,
                    icon: file.text ? <FileTextOutlined/> : <FileOutlined/>,
                    isLeaf: true,
                    disableCheckbox: cannotDelete(state, file) !== null,
                })),
            };
        })
        .filter(group => group.children.length > 0), [files, state, isSmall, menuOf]);

    const [expanded, setExpanded] = React.useState(() => GROUPS.filter(group => group.key !== "misc").map(group => `group:${group.key}`));

    // Only the pages of the spine move, and only between pages of the spine (not into them)
    const inSpine = path => {
        const file = byPath.get(path);
        return file?.group === "text" && file.spine_index !== null && file.spine_index !== undefined;
    };
    const onDrop = info => {
        const dragged = String(info.dragNode.key);
        const target = String(info.node.key);
        // dropPosition counts from the start of the group: before (-1) or after (1) the target
        const position = info.dropPosition - Number(String(info.node.pos).split("-").pop());
        if (dragged === target || !inSpine(dragged) || !inSpine(target)) {
            return;
        }
        changeSpine(list => {
            const item = list.find(entry => entry.path === dragged);
            const rest = list.filter(entry => entry.path !== dragged);
            const index = rest.findIndex(entry => entry.path === target);
            rest.splice(position < 0 ? index : index + 1, 0, item);
            return rest;
        });
    };

    const checkedFiles = checked.filter(key => byPath.has(key) && !cannotDelete(state, byPath.get(key)));
    // The pages checked that may be merged: XHTML pages of the spine (the server merges them in spine order)
    const checkedPages = checked.filter(key => byPath.has(key) && isMergeablePage(byPath.get(key)));

    return <Flex vertical>
        <Flex gap={4} wrap style={{ padding: "8px 8px 0" }}>
            <Tooltip title="Add images, fonts, style sheets, pages… to the book">
                <Button size="small" icon={<UploadOutlined/>} onClick={operations.addFiles}>Add files…</Button>
            </Tooltip>
            <Button size="small" icon={<FileAddOutlined/>} onClick={operations.newPage}>New XHTML file</Button>
            <Tooltip title={selecting ? "Stop selecting" : "Select files to delete several at once, or pages to merge"}>
                <Button
                    size="small"
                    type={selecting ? "primary" : "default"}
                    icon={<CheckSquareOutlined/>}
                    onClick={() => {
                        setSelecting(value => !value);
                        setChecked([]);
                    }}
                    aria-pressed={selecting}
                >
                    Select
                </Button>
            </Tooltip>
            {selecting && <Button size="small" danger icon={<DeleteOutlined/>} disabled={checkedFiles.length === 0} onClick={() => operations.remove(checkedFiles)}>
                Delete {checkedFiles.length > 0 ? checkedFiles.length : ""}…
            </Button>}
            {selecting && <Tooltip title="Merge the pages checked into the first of them, in the order of the spine">
                <Button size="small" icon={<MergeCellsOutlined/>} disabled={checkedPages.length < 2} onClick={() => merge(checkedPages)}>
                    Merge {checkedPages.length >= 2 ? checkedPages.length : ""}…
                </Button>
            </Tooltip>}
        </Flex>
        <Tree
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
            checkable={selecting}
            checkedKeys={checked}
            onCheck={keys => setChecked(Array.isArray(keys) ? keys : keys.checked)}
            // Drag and drop of the pages of the spine (a mouse; on phones the menu moves them up and down)
            draggable={!selecting && !isSmall ? { icon: false, nodeDraggable: node => inSpine(String(node.key)) } : false}
            allowDrop={({ dropNode, dropPosition }) => dropPosition !== 0 && inSpine(String(dropNode.key))}
            onDrop={onDrop}
            style={{ padding: 8 }}
        />
        {state.removed?.length > 0 && <Text type="secondary" style={{ padding: "0 16px 8px", fontSize: 12 }}>
            Deleted since the last save: {state.removed.map(baseName).join(", ")}
        </Text>}
        {dialogs}
        {mergeDialogs}
    </Flex>;
}
