import FileManagerTreeSelect from "@CoreBundle/components/file-manager/FileManagerTreeSelect";
import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { useTracker } from "@AnimeBundle/components/TrackerContext";
import ExternalTitleLink from "@AnimeBundle/components/ExternalTitleLink";
import PlexmatchSection, { seriesFolderOf } from "@AnimeBundle/components/season-folders/PlexmatchSection";
import {
    ReorganizationDrawer,
    ReorganizationPreview,
    useReorganizationApply,
    useReorganizationPreview,
} from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { FolderOpenOutlined, GlobalOutlined } from "@ant-design/icons";
import { Col, Divider, Form, Input, InputNumber, Row } from "antd";
import React from "react";

const MAX_OFFSET = 10000;

// The ".plexmatch" inputs when the dialog opens: written, with the suggested title, never replacing an existing file
const PLEXMATCH_DEFAULTS = { write: true, title: "" };

function parseAnimeId(url, trackerConfig) {
    const match = typeof url === "string" ? url.match(trackerConfig.animeUrlPattern) : null;
    return match ? Number.parseInt(match[1]) : null;
}

/**
 * Create or edit a season folder: the anime (create only), the folder and the episode offset, with the server
 * preview of what happens to every download of the anime, reloaded whenever the inputs change. "Apply" executes
 * exactly the preview shown (its fingerprint), and only when it matches the inputs and has no blocking error.
 *
 * The same request also covers the ".plexmatch" of the series folder (see PlexmatchSection): whether it is written,
 * its title (empty: the suggested title of season 1) and whether an existing file with other content is replaced.
 * The replace tick belongs to one anime and one series folder: changing either, or turning writing off, clears it.
 * A title typed or picked for one anime is cleared when another anime is entered (create only).
 *
 * @param {Object|null} season the season folder to edit ({id, folder, episode_offset}), null to create one
 * @param {() => void} onApplied after a successful execution (the modal closes itself)
 * @param {() => void} onFailed after a failed execution (an operation may be left waiting for its recovery)
 */
export default function SeasonFolderModal({ open, setOpen, season = null, onApplied, onFailed }) {
    const isEdit = season !== null;
    const { tracker, trackerConfig } = useTracker();
    const api = useBackendApi();
    const [form] = Form.useForm();

    const url = Form.useWatch("url", form);
    const folder = Form.useWatch("folder", form);
    const offset = Form.useWatch("episode_offset", form);
    const animeId = isEdit ? season.id : parseAnimeId(url, trackerConfig);

    const [plexmatch, setPlexmatch] = React.useState(PLEXMATCH_DEFAULTS);
    // The last anime the title was kept for: a title typed before the url is entered is kept, one typed for
    // another anime is not
    const [titleAnimeId, setTitleAnimeId] = React.useState(null);
    if (animeId && animeId !== titleAnimeId) {
        if (titleAnimeId !== null) {
            setPlexmatch(current => ({ ...current, title: "" }));
        }
        setTitleAnimeId(animeId);
    }
    // The ".plexmatch" the replace tick was given for (tracker, anime, series folder), null when not ticked
    const [replaceFor, setReplaceFor] = React.useState(null);
    const replaceKey = `${tracker}:${animeId ?? ""}:${folder ? seriesFolderOf(folder) : ""}`;
    if (replaceFor !== null && replaceFor !== replaceKey) {
        // Another anime or series folder: the tick never carries over to another file
        setReplaceFor(null);
    }
    const plexmatchReplace = plexmatch.write && replaceFor === replaceKey;

    // Body of the preview and of the execution; null while the inputs are incomplete or out of range
    const request = React.useMemo(() => {
        if (!open || !animeId || !folder || !Number.isInteger(offset) || Math.abs(offset) > MAX_OFFSET) {
            return null;
        }
        // Sent in the preview and in the execution alike, so the fingerprint covers them
        const plexmatchFields = {
            plexmatch_write: plexmatch.write,
            plexmatch_title: plexmatch.title.trim() || null,
            plexmatch_replace: plexmatchReplace,
        };
        return isEdit
            ? { folder, episode_offset: offset, ...plexmatchFields }
            : { id: animeId, folder, episode_offset: offset, ...plexmatchFields };
    }, [open, isEdit, animeId, folder, offset, plexmatch, plexmatchReplace]);

    const fetchPreview = React.useCallback(data => isEdit
        ? api.seasonFolders().editPreview(tracker, season.id, data)
        : api.seasonFolders().preview(tracker, data), [api, isEdit, tracker, season]);

    const preview = useReorganizationPreview(request, `${tracker}:${isEdit ? season.id : "new"}`, fetchPreview);

    const execute = React.useCallback(body => {
        const seasonFolders = api
            .withLoadingMessage({
                key: "season-folder-apply-loader",
                loadingContent: "Moving the files...",
                successContent: isEdit ? "Season folder updated" : "Season folder created",
                // The server messages are full sentences
                duration: 5,
            })
            .seasonFolders();
        return isEdit ? seasonFolders.edit(tracker, season.id, body) : seasonFolders.add(tracker, body);
    }, [api, isEdit, tracker, season]);

    const { apply, applying, applyError, clearApplyError } = useReorganizationApply(preview, execute, {
        confirmTitle: isEdit ? "Apply the changes to this season folder?" : "Create this season folder?",
        okText: "Apply",
        messageKey: "season-folder-apply-loader",
        successText: isEdit ? "Season folder updated" : "Season folder created",
        onApplied: () => {
            setOpen(false);
            onApplied?.();
        },
        onFailed: () => onFailed?.(),
    });

    const initialValues = React.useMemo(() => isEdit
        ? { folder: season.folder, episode_offset: season.episode_offset ?? 0 }
        : { episode_offset: 0 }, [isEdit, season]);

    return (
        <ReorganizationDrawer
            open={open}
            title={isEdit
                ? <span>Edit season folder ({trackerConfig.label})</span>
                : <span>Add season folder ({trackerConfig.label})</span>}
            onClose={() => setOpen(false)}
            onClosed={() => {
                preview.reset();
                clearApplyError();
                // The component stays mounted between openings
                setPlexmatch(PLEXMATCH_DEFAULTS);
                setReplaceFor(null);
                setTitleAnimeId(null);
            }}
            okText="Apply"
            onOk={apply}
            okDisabled={!preview.canApply}
            loading={applying}
        >
            <Form
                form={form}
                layout="vertical"
                name={isEdit ? "edit_season_folder_modal" : "add_season_folder_modal"}
                clearOnDestroy={true}
                initialValues={initialValues}
            >
                {isEdit ? (
                    <Form.Item label={trackerConfig.label}>
                        <ExternalTitleLink
                            id={season.id}
                            url={trackerConfig.buildAnimeUrl(season.id)}
                            fetchTitle={() => api.tracker().animeTitle(tracker, season.id)}
                        />
                    </Form.Item>
                ) : (
                    <Form.Item
                        label={`Url ${trackerConfig.label}`}
                        name="url"
                        rules={[
                            { required: true, message: "Please input season url." },
                            { pattern: trackerConfig.animeUrlPattern, message: `Invalid ${trackerConfig.label} url.` }
                        ]}
                        extra={animeId ? (
                            <ExternalTitleLink
                                key={animeId}
                                id={animeId}
                                url={trackerConfig.buildAnimeUrl(animeId)}
                                fetchTitle={() => api.tracker().animeTitle(tracker, animeId)}
                            />
                        ) : null}
                    >
                        <Input
                            prefix={<GlobalOutlined />}
                            placeholder={trackerConfig.animePlaceholder}
                            autoFocus
                        />
                    </Form.Item>
                )}
                <Row gutter={16}>
                    <Col xs={24} md={16}>
                        <Form.Item
                            label="Folder"
                            name="folder"
                            rules={[{ required: true, message: "Please input season folder." }]}
                        >
                            <FileManagerTreeSelect
                                apiUrl={api.fmUrl()}
                                prefix={<FolderOpenOutlined />}
                                placeholder="Folder"
                                showSearch
                                treeLine
                                style={{ width: "100%" }}
                                styles={{
                                    popup: { root: { maxHeight: 400, overflow: "auto" } },
                                }}
                            />
                        </Form.Item>
                    </Col>
                    <Col xs={24} md={8}>
                        <Form.Item
                            label="Episode offset"
                            name="episode_offset"
                            extra="Provider episode N becomes episode N + offset."
                            rules={[{ required: true, message: "Please input the episode offset (0 for none)." }]}
                        >
                            <InputNumber precision={0} min={-MAX_OFFSET} max={MAX_OFFSET} style={{ width: "100%" }} />
                        </Form.Item>
                    </Col>
                </Row>
                <PlexmatchSection
                    preview={preview}
                    animeId={animeId}
                    value={{ write: plexmatch.write, title: plexmatch.title, replace: plexmatchReplace }}
                    onWriteChange={write => {
                        setPlexmatch(current => ({ ...current, write }));
                        if (!write) {
                            setReplaceFor(null);
                        }
                    }}
                    onTitleChange={title => setPlexmatch(current => ({ ...current, title }))}
                    onReplaceChange={replace => setReplaceFor(replace ? replaceKey : null)}
                />
            </Form>
            <Divider titlePlacement="start" style={{ marginTop: 0 }}>Preview</Divider>
            <ReorganizationPreview
                preview={preview}
                applyError={applyError}
                onDismissApplyError={clearApplyError}
                incompleteText={isEdit
                    ? "Choose the folder and the offset to see what happens to the downloads of the anime."
                    : "Enter the anime url, the folder and the offset to see what happens to the downloads of the anime."}
            />
        </ReorganizationDrawer>
    );
}
