import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import ExternalTitleLink, { useAnimeTitleRequests } from "@AnimeBundle/components/ExternalTitleLink";
import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import useIsAnimeAdmin from "@AnimeBundle/components/useIsAnimeAdmin";
import { useDetailDrawer, useDetailHost } from "@AnimeBundle/components/detail/DetailDrawerContext";
import DownloadsSummary from "@AnimeBundle/components/detail/DownloadsSummary";
import { TRACKER_TAG_CATALOG } from "@AnimeBundle/components/downloads/downloadCatalogs";
import { joinPath } from "@AnimeBundle/components/library-check/libraryCheckCatalogs";
import MissingEpisodes from "@AnimeBundle/components/season-folders/MissingEpisodes";
import { ContentBlock } from "@AnimeBundle/components/season-folders/PlexmatchSection";
import { CatalogTag, errorDetail, formatOffset } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import {
    CopyableValue,
    DetailDescriptions,
    DetailLayout,
    DetailSection,
} from "@CoreBundle/components/detail/DetailDrawer";
import { formatDateTimeFromIso } from "@CoreBundle/format-utils";
import {
    CheckCircleOutlined,
    DeleteOutlined,
    DisconnectOutlined,
    EditOutlined,
    ExclamationCircleOutlined,
    StopOutlined,
} from "@ant-design/icons";
import { Alert, Button, Space, Table, Tag, Tooltip, Typography } from "antd";
import { FILMS_LIBRARY, LIBRARY_CATALOG } from "@AnimeBundle/components/libraryPaths";
import React from "react";

const { Text, Link } = Typography;

const noMargin = { marginInlineEnd: 0 };

/**
 * What the season folder detail knows about the ".plexmatch" of the series folder (its "plexmatch.status")
 */
const PLEXMATCH_STATUS_CATALOG = {
    present: {
        text: "Present",
        color: "success",
        icon: <CheckCircleOutlined />,
        description: "The series folder has a .plexmatch: its content is below.",
    },
    missing: {
        text: "Missing",
        color: "warning",
        icon: <ExclamationCircleOutlined />,
        description: "The series folder has no .plexmatch: Plex matches the series by its folder name. Editing the season folder can write one.",
    },
    unavailable: {
        text: "Unavailable",
        color: "default",
        icon: <StopOutlined />,
        description: "The season folder has no series folder above it (it is at the library root or in the temp folder): there is no place for a .plexmatch.",
    },
    unreachable: {
        text: "Library unreachable",
        color: "default",
        icon: <DisconnectOutlined />,
        description: "The library could not be read: it is unknown whether the .plexmatch exists.",
    },
};

/**
 * The other season folders of the same tracker with exactly the same folder (e.g. the parts of a season split on
 * the tracker, told apart by their offsets): each one opens its own detail
 */
function SharedFolders({ tracker, shared }) {
    const { openDetail } = useDetailDrawer();
    const trackerLabel = TRACKER_CATALOG[tracker]?.label ?? tracker;
    return (
        <Space orientation="vertical" size={4} style={{ width: "100%" }}>
            <Text type="secondary">
                Other {trackerLabel} anime use exactly this folder; their episodes are told apart by the offsets.
            </Text>
            <Table
                size="small"
                rowKey="id"
                dataSource={shared}
                pagination={false}
                columns={[
                    {
                        title: "Anime",
                        dataIndex: "title",
                        ellipsis: true,
                        render: (title, other) => <Link>{title ?? `${trackerLabel} anime ${other.id}`}</Link>,
                    },
                    {
                        title: <Tooltip title="Provider episode N becomes episode N + offset">Offset</Tooltip>,
                        dataIndex: "episode_offset",
                        width: 90,
                        align: "center",
                        render: offset => formatOffset(offset),
                    },
                ]}
                onRow={other => ({
                    onClick: () => openDetail({ type: "season_folder", tracker, id: other.id }),
                    style: { cursor: "pointer" },
                })}
            />
        </Space>
    );
}

/**
 * The ".plexmatch" of the series folder (the parent of the season folder): its status with what it means, its path
 * (copyable) and, when present, its content
 */
function PlexmatchInfo({ plexmatch }) {
    const config = PLEXMATCH_STATUS_CATALOG[plexmatch.status];
    return (
        <Space orientation="vertical" size={8} style={{ width: "100%" }}>
            <div style={{ display: "flex", flexWrap: "wrap", alignItems: "center", gap: 8 }}>
                <Tag color={config?.color} icon={config?.icon} style={noMargin}>{config?.text ?? plexmatch.status}</Tag>
                {config?.description && <Text type="secondary">{config.description}</Text>}
            </div>
            {plexmatch.folder && (
                <DetailDescriptions
                    column={1}
                    items={[{ key: "path", label: "Path", children: <CopyableValue value={joinPath(plexmatch.folder, ".plexmatch")} /> }]}
                />
            )}
            {plexmatch.status === "present" && plexmatch.content !== null && <ContentBlock content={plexmatch.content} />}
        </Space>
    );
}

/**
 * The detail of a season folder, in the detail drawer, for an explicit tracker (a season folder opened from a
 * download is the one of its trigger tracker, whatever the page shows). It loads
 * GET /{tracker}/season-folders/{id}/details when it opens, after every library change and after a download changed (a
 * retry, or "Add download" closed after a download: the missing episodes and the downloads may be others).
 *
 * - Header: the title of the anime (from the cached list; the tracker and id when it is not in the list any more)
 *   and the tracker tag. Admin actions: Edit (the season folder dialog, in edit mode) and Delete (the delete drawer):
 *   both open above the detail; after an edit the detail reloads, after a delete it leaves the stack.
 * - The tracker link, the creation date, the episode offset and the folder (copyable).
 * - "Same folder": the other season folders of the tracker with exactly this folder, each opening its own detail.
 * - "Missing episodes": the holes of the folder with their reasons, and "Download missing" (see MissingEpisodes); not
 *   for a film.
 * - ".plexmatch": present, missing, unavailable (no series folder) or unreachable (library not readable), with its
 *   path and content.
 * - Downloads: the downloads whose trigger tracker is this anime (the ones the season folder applies to), counted
 *   per state, with the latest ones opening their own detail.
 *
 * @param {string} tracker
 * @param {number} id the anime
 */
export default function SeasonFolderDetail({ tracker, id }) {
    const api = useBackendApi();
    const { libraryVersion, downloadsVersion } = useDetailDrawer();
    const { seasonFolderDialog, openSeasonFolderDelete } = useDetailHost();
    const isAdmin = useIsAnimeAdmin();
    const requestAnimeTitle = useAnimeTitleRequests();
    const trackerConfig = TRACKER_CATALOG[tracker];
    const trackerLabel = trackerConfig?.label ?? tracker;

    const [data, setData] = React.useState(null);
    const [error, setError] = React.useState(null);
    // Bumped when the missing episodes shown turn out to be out of date
    const [reloadToken, setReloadToken] = React.useState(0);
    const reload = React.useCallback(() => setReloadToken(token => token + 1), []);

    React.useEffect(() => {
        let active = true;
        api.seasonFolders()
            .details(tracker, id)
            .then(res => {
                if (active) {
                    setData(res.data);
                    setError(null);
                }
            }, err => {
                if (active) {
                    // A failed reload keeps the last details, with the reason; a 404 after a reload is the season
                    // folder deleted from here, while the drawer closes or leaves it: no warning for that one
                    setError({
                        message: errorDetail(err, "The season folder could not be loaded."),
                        notFound: err?.response?.status === 404,
                    });
                }
            });
        return () => {
            active = false;
        };
    }, [api, tracker, id, libraryVersion, downloadsVersion, reloadToken]);

    const season = data?.season ?? null;

    const items = React.useMemo(() => {
        if (!data) {
            return [];
        }
        return [
            {
                key: "tracker",
                label: trackerLabel,
                wide: true,
                children: trackerConfig ? (
                    <ExternalTitleLink
                        id={id}
                        url={trackerConfig.buildAnimeUrl(id)}
                        initialTitle={data.title}
                        // Not in the cached list any more: the tracker may still know the title
                        fetchTitle={data.title ? null : () => requestAnimeTitle(tracker, id)}
                    />
                ) : id,
            },
            {
                key: "created",
                label: "Created",
                children: formatDateTimeFromIso(data.season.created, "-"),
            },
            data.season.library === FILMS_LIBRARY ? {
                key: "film",
                label: LIBRARY_CATALOG[FILMS_LIBRARY].label,
                children: data.season.parts
                    ? <Tooltip title="Each file is named &quot;<name>_part<N>&quot; so that Plex joins them">A film in parts</Tooltip>
                    : "A film",
            } : {
                key: "offset",
                label: <Tooltip title="Provider episode N becomes episode N + offset">Episode offset</Tooltip>,
                children: formatOffset(data.season.episode_offset ?? 0),
            },
            {
                key: "folder",
                label: data.season.library === FILMS_LIBRARY ? "Folder (films library)" : "Folder",
                wide: true,
                children: <CopyableValue value={data.season.folder} />,
            },
        ];
    }, [data, requestAnimeTitle, tracker, id, trackerConfig, trackerLabel]);

    const actions = isAdmin && season ? (
        <>
            <Tooltip title="Edit folder and offset">
                <Button
                    size="small"
                    type="primary"
                    icon={<EditOutlined />}
                    onClick={() => seasonFolderDialog.openDialog(tracker, id, season)}
                >
                    Edit
                </Button>
            </Tooltip>
            <Tooltip title="Delete season folder">
                <Button
                    size="small"
                    danger
                    icon={<DeleteOutlined />}
                    onClick={() => openSeasonFolderDelete(tracker, season)}
                >
                    Delete
                </Button>
            </Tooltip>
        </>
    ) : null;

    return (
        <DetailLayout
            title={data?.title ?? `${trackerLabel} anime ${id}`}
            tags={<CatalogTag catalog={TRACKER_TAG_CATALOG} value={tracker} style={noMargin} />}
            actions={actions}
            loading={!data && !error}
            error={data ? null : error?.message}
        >
            {data && error && !error.notFound && (
                <Alert type="warning" showIcon style={{ marginBottom: 16 }} title="The details could not be reloaded" description={error.message} />
            )}
            {data && (
                <>
                    <DetailDescriptions items={items} />
                    {data.shared?.length > 0 && (
                        <DetailSection title={`Same folder (${data.shared.length})`}>
                            <SharedFolders tracker={tracker} shared={data.shared} />
                        </DetailSection>
                    )}
                    {/* The numbers of a film's files say nothing about missing episodes */}
                    {data.missing && data.missing.skipped !== "film" && (
                        <DetailSection title="Missing episodes">
                            <MissingEpisodes
                                tracker={tracker}
                                id={Number(id)}
                                title={data.title}
                                folder={data.season.folder}
                                shared={data.shared ?? []}
                                missing={data.missing}
                                returnTo={{ type: "season_folder", tracker, id }}
                                onReload={reload}
                            />
                        </DetailSection>
                    )}
                    {/* Films have no .plexmatch: Plex finds them by their "Title (Year)" folder */}
                    {data.plexmatch?.status !== "not_used" && (
                        <DetailSection title=".plexmatch">
                            <PlexmatchInfo plexmatch={data.plexmatch} />
                        </DetailSection>
                    )}
                    <DetailSection title="Downloads">
                        <DownloadsSummary
                            summary={data.downloads}
                            emptyText="No download of this anime yet: the season folder applies to its future downloads."
                        />
                    </DetailSection>
                </>
            )}
        </DetailLayout>
    );
}
