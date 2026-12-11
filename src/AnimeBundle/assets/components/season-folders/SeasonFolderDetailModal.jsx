import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { useTracker } from "@AnimeBundle/components/TrackerContext";
import ExternalTitleLink from "@AnimeBundle/components/ExternalTitleLink";
import SeasonFolderModal from "@AnimeBundle/components/season-folders/SeasonFolderModal";
import {
    formatOffset,
    ReorganizationDrawer,
    ReorganizationPreview,
    useReorganizationApply,
    useReorganizationPreview,
} from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { DeleteOutlined, EditOutlined } from "@ant-design/icons";
import { Button, Descriptions, Divider, Modal, Radio, Space, Tooltip, Typography } from "antd";
import { formatDateTimeFromIso } from "@CoreBundle/format-utils";
import React from "react";

const { Text } = Typography;

const DELETE_MODE_OPTIONS = [
    {
        value: "keep",
        title: "Leave the files where they are",
        description: "Only the association is removed: files, names and episode numbers stay as they are now.",
    },
    {
        value: "temp",
        title: "Move the files back to the temp folder",
        description: "The files go back to the temp folder with the provider names (offset 0), as if the anime had never been associated.",
    },
];

/**
 * Delete a season folder: "keep" (default) leaves the files where they are, "temp" moves them back to the temp
 * folder with the provider names. The server preview of the chosen mode is shown, and the deletion executes exactly
 * that preview (its fingerprint).
 */
function SeasonFolderDeleteModal({ open, setOpen, season, onApplied, onFailed }) {
    const { tracker } = useTracker();
    const api = useBackendApi();
    const [mode, setMode] = React.useState("keep");

    const request = React.useMemo(() => open && season ? { mode } : null, [open, season, mode]);

    const fetchPreview = React.useCallback(
        data => api.seasonFolders().deletePreview(tracker, season.id, data),
        [api, tracker, season]
    );

    // A radio choice is a single click: no need to wait before loading its preview
    const preview = useReorganizationPreview(request, `${tracker}:${season?.id}`, fetchPreview, 0);

    const execute = React.useCallback(body => api
        .withLoadingMessage({
            key: "season-folder-delete-loader",
            loadingContent: body.mode === "temp" ? "Moving the files back to temp..." : "Deleting season folder...",
            successContent: "Season folder deleted",
            // The server messages are full sentences
            duration: 5,
        })
        .seasonFolders()
        .delete(tracker, season.id, body), [api, tracker, season]);

    const { apply, applying, applyError, clearApplyError } = useReorganizationApply(preview, execute, {
        confirmTitle: "Delete this season folder?",
        okText: "Delete",
        okDanger: true,
        messageKey: "season-folder-delete-loader",
        successText: "Season folder deleted",
        onApplied: () => {
            setOpen(false);
            onApplied?.();
        },
        onFailed: () => onFailed?.(),
    });

    return (
        <ReorganizationDrawer
            open={open}
            title="Delete season folder"
            onClose={() => setOpen(false)}
            onClosed={() => {
                setMode("keep");
                preview.reset();
                clearApplyError();
            }}
            okText="Delete"
            okDanger
            onOk={apply}
            okDisabled={!preview.canApply}
            loading={applying}
        >
            <Radio.Group
                value={mode}
                onChange={e => setMode(e.target.value)}
                orientation="vertical"
                disabled={applying}
            >
                {DELETE_MODE_OPTIONS.map(option => (
                    <Radio key={option.value} value={option.value}>
                        <Text strong>{option.title}</Text>
                        {option.value === "keep" && <Text type="secondary"> (default)</Text>}
                        <Text type="secondary" style={{ display: "block" }}>{option.description}</Text>
                    </Radio>
                ))}
            </Radio.Group>
            <Divider titlePlacement="start">Preview</Divider>
            <ReorganizationPreview
                preview={preview}
                applyError={applyError}
                onDismissApplyError={clearApplyError}
                incompleteText="Choose what happens to the files."
            />
        </ReorganizationDrawer>
    );
}

/**
 * Details of a season folder, with the edit and delete dialogs.
 *
 * @param {() => void} onChanged after a successful edit or deletion (the details close: they are stale)
 * @param {() => void} onFailed after a failed edit or deletion (an operation may be left waiting for its recovery)
 */
export default function SeasonFolderDetailModal({ open, setOpen, selectedId, onChanged, onFailed }) {
    const [loading, setLoading] = React.useState(true);
    const [data, setData] = React.useState(null);
    const [editOpen, setEditOpen] = React.useState(false);
    const [deleteOpen, setDeleteOpen] = React.useState(false);
    const { tracker, trackerConfig } = useTracker();

    const api = useBackendApi();

    const afterOpenChange = React.useCallback(opened => {
        if (!opened) {
            setLoading(true);
            setData(null);
            return;
        }
        setLoading(true);
        api
            .withErrorHandling()
            .seasonFolders()
            .getId(tracker, selectedId)
            .then(res => {
                setData(res.data);
                setLoading(false);
            })
            .catch(() => setLoading(false));
    }, [selectedId, tracker, api]);

    const onOperationApplied = React.useCallback(() => {
        setOpen(false);
        onChanged?.();
    }, [setOpen, onChanged]);

    const items = React.useMemo(() => {
        if (!data) {
            return [];
        }
        return [
            {
                key: 1,
                label: trackerConfig.label,
                children: (
                    <ExternalTitleLink
                        id={data.id}
                        url={trackerConfig.buildAnimeUrl(data.id)}
                        fetchTitle={() => api.tracker().animeTitle(tracker, data.id)}
                    />
                ),
                span: 2,
            },
            {
                key: 2,
                label: 'Created',
                children: formatDateTimeFromIso(data.created),
                span: 2,
            },
            {
                key: 3,
                label: 'Folder',
                children: data.folder,
                span: 3,
            },
            {
                key: 4,
                label: <Tooltip title="Provider episode N becomes episode N + offset">Episode offset</Tooltip>,
                children: formatOffset(data.episode_offset ?? 0),
                span: 1,
            },
        ];
    }, [data, tracker, trackerConfig, api]);

    return (
        <>
            <Modal
                title={
                    <Space>
                        <span>Season details</span>
                        <Tooltip title="Edit folder and offset">
                            <Button
                                shape="circle"
                                icon={<EditOutlined />}
                                disabled={!data}
                                onClick={() => setEditOpen(true)}
                            />
                        </Tooltip>
                        <Tooltip title="Delete season folder">
                            <Button
                                shape="circle"
                                color="danger"
                                variant="outlined"
                                icon={<DeleteOutlined />}
                                disabled={!data}
                                onClick={() => setDeleteOpen(true)}
                            />
                        </Tooltip>
                    </Space>
                }
                footer={null}
                loading={loading}
                open={open}
                afterOpenChange={afterOpenChange}
                onCancel={() => setOpen(false)}
                destroyOnHidden
            >
                <Descriptions column={4} layout="vertical" items={items} />
            </Modal>
            {data && (
                <SeasonFolderModal
                    open={editOpen}
                    setOpen={setEditOpen}
                    season={data}
                    onApplied={onOperationApplied}
                    onFailed={onFailed}
                />
            )}
            <SeasonFolderDeleteModal
                open={deleteOpen}
                setOpen={setDeleteOpen}
                season={data}
                onApplied={onOperationApplied}
                onFailed={onFailed}
            />
        </>
    );
}
