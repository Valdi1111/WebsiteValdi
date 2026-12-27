import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import {
    ReorganizationDrawer,
    ReorganizationPreview,
    useReorganizationApply,
    useReorganizationPreview,
} from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { Divider, Radio, Typography } from "antd";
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
 *
 * The tracker is explicit, never the one selected in the page: the season folder detail may show the season folder
 * of a download's trigger tracker. The detail drawer opens it next to itself (not inside), so that it stacks above.
 *
 * @param {string} tracker the tracker of the season folder
 * @param {?{id: number, folder: string, episode_offset: number}} season the season folder to delete
 * @param {() => void} [onApplied] after a successful deletion (the drawer closes itself)
 * @param {() => void} [onFailed] after a failed deletion (an operation may be left waiting for its recovery)
 */
export default function SeasonFolderDeleteModal({ open, setOpen, tracker, season, onApplied, onFailed }) {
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
                    <Radio key={option.value} value={option.value} styles={{ icon: { alignSelf: "flex-start", marginTop: 3 } }}>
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
