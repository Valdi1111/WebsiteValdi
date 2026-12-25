import { ancestorIds, folderFromId, parentId, ROOT_ID } from "@CoreBundle/components/file-manager/address";
import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import { ArrowUpOutlined, HomeOutlined } from "@ant-design/icons";
import { Button, Dropdown, Flex, theme as antdTheme, Tooltip, Typography } from "antd";
import React from "react";
import { Link } from "react-router";

const { Text } = Typography;

// Folders shown between the root and the open one; the others go in the menu of "…"
const PARENTS_SHOWN = 1;

// A name that shrinks with the header and ends in "…" instead of pushing the search away
const ELLIPSIS = { display: "block", overflow: "hidden", textOverflow: "ellipsis", whiteSpace: "nowrap" };

/**
 * Where the open folder is, on one line: a button for the folder above, the root, the folders on the way (the ones in
 * the middle in the menu of "…") and the open one. Each is a link, so it can also be opened in another tab.
 *
 * On a phone there is room for the button and the open folder only. While something is searched the open folder is a
 * link too: it leads back to its files.
 */
export default function FolderPath() {
    const { selectedFolder, addressOf, setSelectedFolder, searching, isMobile } = useFileManager();
    const { token } = antdTheme.useToken();

    const isRoot = selectedFolder.id === ROOT_ID;
    const above = ancestorIds(selectedFolder.id).slice(1).map(folderFromId);
    const hidden = above.slice(0, Math.max(0, above.length - PARENTS_SHOWN));
    const parents = above.slice(hidden.length);

    const separator = <Text type="secondary" aria-hidden="true">/</Text>;
    const link = (folder, content, style) => <Link
        to={addressOf(folder)}
        title={folder.title}
        style={{ ...ELLIPSIS, color: token.colorTextSecondary, ...style }}
    >
        {content}
    </Link>;
    const current = isRoot ? <><HomeOutlined/> Root</> : selectedFolder.title;

    return <Flex align="center" gap={8} style={{ flex: 1, minWidth: 0 }}>
        <Tooltip title="Go to the folder above">
            <Button
                icon={<ArrowUpOutlined/>}
                disabled={isRoot}
                onClick={() => setSelectedFolder(folderFromId(parentId(selectedFolder.id)))}
                aria-label="Go to the folder above"
            />
        </Tooltip>
        <Flex component="nav" aria-label="Folder path" align="center" gap={6} style={{ flex: 1, minWidth: 0 }}>
            {!isMobile && !isRoot && <>
                {link(folderFromId(ROOT_ID), <HomeOutlined aria-label="Root"/>, { flexShrink: 0 })}
                {separator}
                {hidden.length > 0 && <>
                    <Dropdown
                        trigger={['click']}
                        menu={{
                            items: hidden.map(folder => ({
                                key: folder.id,
                                label: <Link to={addressOf(folder)}>{folder.title}</Link>,
                                // Enter right after Tab is for the item, not for its link
                                onClick: ({ domEvent }) => domEvent.target.closest('a') || setSelectedFolder(folder),
                            })),
                        }}
                    >
                        <Button type="text" size="small" aria-label="Folders in between" style={{ paddingInline: 4 }}>…</Button>
                    </Dropdown>
                    {separator}
                </>}
                {parents.map(folder => <React.Fragment key={folder.id}>
                    {link(folder, folder.title, { flex: "0 1 auto", minWidth: 24 })}
                    {separator}
                </React.Fragment>)}
            </>}
            {searching
                ? link(selectedFolder, current, { flex: "0 1 auto", minWidth: 24 })
                : <Text strong title={selectedFolder.title} aria-current="page" style={{ ...ELLIPSIS, flex: "0 1 auto", minWidth: 24 }}>
                    {current}
                </Text>}
        </Flex>
    </Flex>;
}
