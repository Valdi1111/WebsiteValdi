import { errorDetail } from "@CoreBundle/api-utils";
import RelativeTime from "@CoreBundle/components/admin/RelativeTime";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { folderFromId, parentId, ROOT_ID } from "@CoreBundle/components/file-manager/address";
import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import EntryIcon from "@CoreBundle/components/file-manager/files/EntryIcon";
import { describePlayback } from "@CoreBundle/components/playback/playback";
import PlaybackProgress from "@CoreBundle/components/playback/PlaybackProgress";
import { CloseOutlined, HistoryOutlined } from "@ant-design/icons";
import { Alert, App, Button, Drawer, Empty, Flex, Skeleton, theme as antdTheme, Tooltip, Typography } from "antd";
import React from "react";
import "../search/SearchResults.css";

const { Text } = Typography;

/**
 * A file of the list, as a result of the search looks. A click shows it in its folder, with the preview.
 */
function RecentFile({ file, onOpen, onRemove }) {
    const folder = folderFromId(parentId(file.id));
    const path = folder.id === ROOT_ID ? "Root" : folder.key.slice(1).replaceAll("/", " / ");
    const played = file.position !== null;

    return <li className="fm-result" onClick={onOpen}>
        <EntryIcon entry={file} size={28}/>
        <div className="fm-result-text">
            <button type="button" className="fm-result-name" title={file.title}>{file.title}</button>
            <Text type="secondary" className="fm-result-path" title={path}><bdi dir="ltr">{path}</bdi></Text>
            <Flex align="center" gap={6}>
                {played && <PlaybackProgress saved={file} type={file.type}/>}
                <Text type="secondary" style={{ fontSize: 12, lineHeight: 1.5 }}>
                    {played && <>{describePlayback(file, file.type)} · </>}
                    <RelativeTime iso={file.opened_at}/>
                </Text>
            </Flex>
        </div>
        <Tooltip title={played ? "Remove, and forget its position" : "Remove"}>
            <Button
                type="text"
                size="small"
                icon={<CloseOutlined/>}
                onClick={event => {
                    event.stopPropagation();
                    onRemove();
                }}
                aria-label={`Remove ${file.title}`}
            />
        </Tooltip>
    </li>;
}

/**
 * "Recent files" in the header: a drawer with the files the user opened or played last in this file manager, the newest
 * first. The server leaves out the ones that are no longer there. Loaded at each opening.
 *
 * Removing a file, or all of them, also forgets where the videos were left: it is the same thing on the server.
 */
export default function RecentFiles() {
    const { api, positions, showFile } = useFileManager();
    const { modal } = App.useApp();
    const { token } = antdTheme.useToken();
    const { isMobile, size, resizable } = useDrawerSize("min(480px, 95vw)");
    const [open, setOpen] = React.useState(false);
    // Null while they are loading
    const [files, setFiles] = React.useState(null);
    const [error, setError] = React.useState(null);
    const [attempt, setAttempt] = React.useState(0);

    React.useEffect(() => {
        if (!open) {
            return undefined;
        }
        let active = true;
        setFiles(null);
        setError(null);
        api.fmRecent().then(
            res => active && setFiles(res.data),
            err => active && setError(errorDetail(err)),
        );
        return () => {
            active = false;
        };
    }, [api, open, attempt]);

    const show = file => {
        setOpen(false);
        showFile(file);
    };
    const remove = file => api.withErrorHandling().fmRemoveRecent(file.id).then(() => {
        setFiles(previous => previous.filter(({ id }) => id !== file.id));
        positions.set(file.id, null);
    }, () => {});
    const clear = () => modal.confirm({
        title: "Clear the recent files?",
        content: "The videos also lose the position they were left at, and the mark of the ones watched.",
        okText: "Clear",
        okButtonProps: { danger: true },
        onOk: () => api.withErrorHandling().fmClearRecent().then(() => {
            setFiles([]);
            positions.replace([]);
        }, () => {}),
    });

    let content;
    if (error !== null) {
        content = <Alert
            type="error"
            showIcon
            title="The recent files could not be loaded"
            description={error}
            action={<Button size="small" onClick={() => setAttempt(previous => previous + 1)}>Try again</Button>}
        />;
    } else if (files === null) {
        content = <Skeleton active/>;
    } else if (files.length === 0) {
        content = <Empty description="The files you open and the videos you play are listed here"/>;
    } else {
        content = <ul
            className="fm-results"
            style={{ '--fm-result-border': token.colorBorderSecondary, '--fm-result-active': token.colorPrimaryBorder }}
        >
            {files.map(file => <RecentFile
                key={file.id}
                file={file}
                onOpen={() => show(file)}
                onRemove={() => remove(file)}
            />)}
        </ul>;
    }

    return <>
        {/* On a phone it would stay open over the drawer */}
        <Tooltip title={isMobile ? null : "Recent files"}>
            <Button icon={<HistoryOutlined/>} onClick={() => setOpen(true)} aria-label="Recent files"/>
        </Tooltip>
        <Drawer
            open={open}
            title="Recent files"
            placement="right"
            size={size}
            resizable={resizable}
            destroyOnHidden
            onClose={() => setOpen(false)}
            styles={{ body: { padding: isMobile ? 12 : 24 } }}
            extra={files?.length > 0 && <Button onClick={clear}>Clear</Button>}
        >
            {content}
        </Drawer>
    </>;
}
