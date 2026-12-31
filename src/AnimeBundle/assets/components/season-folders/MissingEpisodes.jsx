import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { useDetailDrawer, useDetailHost } from "@AnimeBundle/components/detail/DetailDrawerContext";
import { DOWNLOAD_STATE_CATALOG, PROVIDER_CATALOG, describeDownloadResult } from "@AnimeBundle/components/downloads/downloadCatalogs";
import { CatalogTag, errorDetail } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import useIsAnimeAdmin from "@AnimeBundle/components/useIsAnimeAdmin";
import {
    CheckCircleOutlined,
    ClockCircleOutlined,
    CloseCircleOutlined,
    DeleteOutlined,
    DownloadOutlined,
    ExclamationCircleFilled,
    FileUnknownOutlined,
    GlobalOutlined,
    MinusCircleOutlined,
    ReloadOutlined,
    SearchOutlined,
    StopOutlined,
} from "@ant-design/icons";
import { Alert, App, Button, Input, Space, Table, Tag, Tooltip, Typography } from "antd";
import React from "react";

const { Text, Link } = Typography;

const noMargin = { marginInlineEnd: 0 };

// Seconds: the server messages are full sentences
const ACTION_MESSAGE_DURATION = 5;

// A tooltip with more ranges than this is cut (the detail lists them all)
const MAX_RANGES = 30;

/**
 * Why an episode is not available (the "reason" of the rows of EpisodesMissing)
 */
export const MISSING_REASON_CATALOG = {
    never_downloaded: {
        text: "Never downloaded",
        color: "red",
        icon: <MinusCircleOutlined />,
        description: "No file and no download has this episode (refused downloads do not count).",
    },
    failed: {
        text: "Failed",
        color: "error",
        icon: <CloseCircleOutlined />,
        description: "Its download failed, or still waits for the link: Retry tries again now.",
    },
    cancelled: {
        text: "Cancelled",
        color: "default",
        icon: <StopOutlined />,
        description: "Its download was cancelled: only Retry starts it again.",
    },
    file_missing: {
        text: "File missing",
        color: "volcano",
        icon: <FileUnknownOutlined />,
        description: "It was downloaded, but its file is not in the folder. The Library check page finds a file that was moved or renamed; Redownload gets it again.",
    },
    in_progress: {
        text: "In progress",
        color: "processing",
        icon: <ClockCircleOutlined />,
        description: "Queued or being downloaded: not counted as missing.",
    },
    removed: {
        text: "Removed",
        color: "purple",
        icon: <DeleteOutlined />,
        description: "Marked as removed in the Library check: gone on purpose, not counted as missing and never proposed for download.",
    },
};

/**
 * The options of the filter on the "Missing" column of a table: the rows with missing episodes. "Not on disk" also
 * looks at the files, so the counts of the rows change with it; it wins when both are chosen.
 */
export const MISSING_FILTER_CATALOG = {
    missing: { text: "Missing episodes", color: "orange" },
    not_on_disk: { text: "Not on disk", color: "red" },
};

/**
 * The first ranges of a long list ("1, 3-5, …"), for a tooltip or a row
 */
export function firstRanges(episodes) {
    const ranges = episodes.split(", ");
    return ranges.length > MAX_RANGES ? `${ranges.slice(0, MAX_RANGES).join(", ")}, …` : episodes;
}

/**
 * The "Missing" cell of the season folders and anime list tables: how many episodes are missing, with which ones in the
 * tooltip. In the season folders table the count is the one of the whole folder: when several anime share it, the tooltip
 * says how many are of this one.
 *
 * @param {?{count: number, episodes: string, own: number, disk_read: boolean}} missing null when nothing is looked for (a film, the temp
 *        folder, an anime that is not downloaded automatically): nothing shown
 */
export function MissingCount({ missing }) {
    if (!missing) {
        return null;
    }
    if (missing.count === 0) {
        return <Text type="secondary">0</Text>;
    }
    return (
        <Tooltip
            title={
                <>
                    <div>Missing: {firstRanges(missing.episodes)}</div>
                    {missing.own !== missing.count && (
                        <div>{missing.own} of this anime, the others of the anime that share the folder.</div>
                    )}
                    <div>
                        {missing.disk_read
                            ? "From the downloads and the files on disk."
                            : "From the downloads only: the \"Not on disk\" filter and the detail also look at the files."}
                    </div>
                </>
            }
        >
            <Tag color="orange" style={noMargin}>{missing.count}</Tag>
        </Tooltip>
    );
}

/**
 * The missing episodes the page did not have, as sentences; null when it had them all
 *
 * @param {MissingEpisodesSearch} search
 */
export function notFoundText(search) {
    if (!search.not_found) {
        return null;
    }
    const provider = PROVIDER_CATALOG[search.provider]?.text ?? search.provider;
    return search.partial
        ? `The page does not have ${search.not_found} in its language. ${provider} has other episodes of this anime in another language: if they are among them, open one there and use its URL.`
        : `The page does not have ${search.not_found}: ${provider} may number the episodes differently, or not have them.`;
}

/**
 * Whether another page may help: this one could not be used, or does not have every episode
 */
function needsAnotherPage(search) {
    return ["no_page", "unreadable", "other_anime"].includes(search?.status) || (search?.status === "ready" && (!search.found || !!search.not_found));
}

const SEARCH_TITLES = {
    no_page: "Which page has this anime?",
    unreadable: "The provider page could not be read",
    other_anime: "The page is of another anime",
    nothing_missing: "Nothing to look for",
    library_unreachable: "The library could not be read",
};

/**
 * What the last search found, when "Add download" alone does not say it
 *
 * @param {MissingEpisodesSearch} search
 */
function SearchResult({ search }) {
    if (search.status !== "ready") {
        return (
            <Alert
                type={search.status === "nothing_missing" ? "info" : "warning"}
                showIcon
                title={SEARCH_TITLES[search.status] ?? search.status}
                description={
                    <>
                        <div>{search.message}</div>
                        {search.page_url && <div style={{ wordBreak: "break-all" }}>{search.page_url}</div>}
                    </>
                }
            />
        );
    }
    const notFound = notFoundText(search);
    if (!notFound) {
        return search.found ? null : <Alert type="info" showIcon title={`The page does not have ${search.not_out} yet`} />;
    }
    return (
        <Alert
            type="warning"
            showIcon
            title={search.found ? `Not every episode is on the page (it has ${search.found})` : "None of the missing episodes is on the page"}
            description={
                <>
                    <div>{notFound}</div>
                    <div style={{ wordBreak: "break-all" }}>{search.page_url}</div>
                </>
            }
        />
    );
}

/**
 * "Download missing" (admins): asks the server which episodes of the provider page are the missing ones of this anime,
 * then opens "Add download" with them. Nothing is downloaded before its preview is confirmed.
 *
 * The page is the one of the latest accepted download of the anime. When it cannot be used, or does not have every
 * missing episode, a field asks for the URL of another page of the anime.
 *
 * @param {string} tracker
 * @param {number} id the anime
 * @param {?string} folder its season folder, null without one
 * @param {number} count its missing episodes never downloaded (0: only the ones that may not be out are looked for)
 * @param {DetailTarget} returnTo the detail shown again when "Add download" closes
 * @param {() => void} onStale what the detail shows is out of date: nothing is missing any more, or the library cannot
 *        be read now
 */
function DownloadMissing({ tracker, id, folder, count, returnTo, onStale }) {
    const api = useBackendApi();
    const { openDownloadAdd } = useDetailHost();
    // The last answer (MissingEpisodesSearch)
    const [search, setSearch] = React.useState(null);
    const [error, setError] = React.useState(null);
    // What is loading: "page" (the known page), "url" (the typed one) or null
    const [loading, setLoading] = React.useState(null);
    const [url, setUrl] = React.useState("");
    // The detail may show something else, or be closed, when the answer arrives: no drawer opens then
    const mounted = React.useRef(true);
    React.useEffect(() => {
        mounted.current = true;
        return () => {
            mounted.current = false;
        };
    }, []);

    const look = typedUrl => {
        if (loading !== null) {
            return;
        }
        setLoading(typedUrl === null ? "page" : "url");
        setError(null);
        api.listAnime()
            .searchMissing(tracker, id, typedUrl)
            .then(({ data }) => {
                if (!mounted.current) {
                    return;
                }
                setSearch(data);
                if (data.status === "nothing_missing" || data.status === "library_unreachable") {
                    onStale();
                } else if (data.status === "ready" && data.episodes.length > 0) {
                    const notFound = notFoundText(data);
                    // One number, not a range nor a list
                    const single = /^\d+$/.test(data.found);
                    openDownloadAdd({
                        url: data.page_url,
                        episodeUrls: data.episodes.map(episode => episode.episode_url),
                        label: single ? "Only the missing episode" : "Only the missing episodes",
                        note: (
                            <Alert
                                type={notFound ? "warning" : "info"}
                                showIcon
                                title={`Missing ${single ? "episode" : "episodes"} ${data.found}`}
                                description={
                                    <>
                                        <div>{folder && `Of the folder ${folder}. `}Check the preview, then press "Download".</div>
                                        {notFound && <div>{notFound}</div>}
                                    </>
                                }
                            />
                        ),
                    }, returnTo);
                }
            }, err => {
                if (mounted.current) {
                    setError(errorDetail(err, "The missing episodes could not be looked for."));
                }
            })
            .finally(() => {
                if (mounted.current) {
                    setLoading(null);
                }
            });
    };

    return (
        <Space orientation="vertical" size={8} style={{ width: "100%" }}>
            <div style={{ display: "flex", flexWrap: "wrap", alignItems: "center", gap: 8 }}>
                <Button
                    size="small"
                    type="primary"
                    icon={<DownloadOutlined />}
                    loading={loading === "page"}
                    disabled={loading === "url"}
                    onClick={() => look(null)}
                >
                    Download missing{count > 0 && ` (${count})`}
                </Button>
                <Text type="secondary">
                    Looks for the episodes never downloaded on the page of the last download, then opens "Add download"
                    with its preview.
                </Text>
            </div>
            {search && <SearchResult search={search} />}
            {error && <Alert type="error" showIcon title="The search failed" description={error} />}
            {(needsAnotherPage(search) || error) && (
                <Space.Compact style={{ width: "100%" }}>
                    <Input
                        prefix={<GlobalOutlined />}
                        placeholder="URL of an episode page of this anime (https://...)"
                        allowClear
                        value={url}
                        onChange={event => setUrl(event.target.value)}
                        onPressEnter={() => url.trim() !== "" && look(url.trim())}
                    />
                    <Button
                        icon={<SearchOutlined />}
                        loading={loading === "url"}
                        disabled={url.trim() === "" || loading === "page"}
                        onClick={() => look(url.trim())}
                    >
                        Look on this page
                    </Button>
                </Space.Compact>
            )}
        </Space>
    );
}

/**
 * The missing episodes in the season folder detail and in the anime detail: the whole numbers that are not available, from
 * the first episode to the last one of the list, each with the reason and the right way to get it.
 *
 * - Never downloaded: "Download missing" (admins, only the ones of this anime: each anime has its own page). Not while
 *   the library cannot be read: an episode added by hand, without download, would be downloaded again.
 * - Failed or cancelled: "Retry"; file missing: "Redownload" (admins). They have a download already, so a new request is not their
 *   way: both use the retry of that download, after a confirmation.
 * - In progress, or removed on purpose: listed, not counted.
 *
 * A row with a download opens it. When more anime share the folder, a column says whose the episodes are, and opens the
 * season folder of the others (an anime whose season folder was deleted, leaving its downloads here, has none to open).
 * The episodes that may not be out yet (reason not_out) are only named under the table, and "Download missing" looks for
 * them too.
 *
 * @param {string} tracker
 * @param {number} id the anime
 * @param {?string} title its title
 * @param {?string} [folder] the season folder; null for an anime without one
 * @param {{id: number, title: ?string}[]} [shared] the other anime of the folder, when missing has their episodes too
 * @param {EpisodesMissing} missing
 * @param {DetailTarget} returnTo the detail this is in
 * @param {() => void} onReload loads the detail again
 */
export default function MissingEpisodes({ tracker, id, title, folder = null, shared = [], missing, returnTo, onReload }) {
    const api = useBackendApi();
    const { message, modal } = App.useApp();
    const { openDetail, notifyDownloadsChanged, requestPendingCheck } = useDetailDrawer();
    const isAdmin = useIsAnimeAdmin();
    const canLook = isAdmin && missing.disk_read;

    if (missing.skipped === "temp") {
        return <Text type="secondary">Not looked for in the temp folder: its files have the numbers of the provider.</Text>;
    }
    if (missing.first === null && missing.rows.length === 0) {
        return <Text type="secondary">Nothing to compare: there is no episode with a number yet, and the list does not say how many there are.</Text>;
    }

    const rows = missing.rows.filter(row => row.reason !== "not_out");
    const notOut = missing.rows.filter(row => row.reason === "not_out");
    const neverDownloaded = missing.rows.filter(row => row.reason === "never_downloaded");
    const countOf = rows => rows.reduce((total, row) => total + row.count, 0);
    const own = countOf(neverDownloaded.filter(row => row.anime_id === id));
    const ownNotOut = countOf(notOut.filter(row => row.anime_id === id));
    const ofOthers = countOf(neverDownloaded.filter(row => row.anime_id !== id && row.anime_id !== null));
    const ofNobody = countOf(neverDownloaded.filter(row => row.anime_id === null));
    const titles = new Map([[id, title], ...shared.map(other => [other.id, other.title])]);

    const onRetry = row => {
        const redownload = row.reason === "file_missing";
        modal.confirm({
            icon: <ExclamationCircleFilled />,
            title: redownload ? `Download episode ${row.episodes} again?` : `Retry episode ${row.episodes}?`,
            content: redownload
                ? "Its file is not in the folder. If it was only moved or renamed, the Library check page can link it again without a download."
                : "Its download is queued again.",
            onOk: () => api
                .withLoadingMessage({ key: "missing-retry-loader", loadingContent: "Retrying download...", successContent: "Done", duration: ACTION_MESSAGE_DURATION })
                .downloads()
                .retry(row.download_id)
                .then(res => {
                    // The detail reloads on it
                    notifyDownloadsChanged();
                    const { type, content } = describeDownloadResult(res.data);
                    message.open({ key: "missing-retry-loader", type, content, duration: ACTION_MESSAGE_DURATION });
                }, err => {
                    // Refused (the message says why): what is shown may be out of date
                    if (err?.response?.status === 409) {
                        requestPendingCheck();
                    }
                    onReload();
                }),
        });
    };

    const columns = [
        {
            title: "Episodes",
            dataIndex: "episodes",
            width: 110,
            render: (episodes, row) => (
                <>
                    <Text strong>{episodes}</Text>
                    {row.count > 1 && <Text type="secondary"> ({row.count})</Text>}
                </>
            ),
        },
        {
            title: "Reason",
            dataIndex: "reason",
            width: 260,
            render: (reason, row) => (
                <Space size={[4, 4]} wrap>
                    <CatalogTag catalog={MISSING_REASON_CATALOG} value={reason} style={noMargin} />
                    {/* Failed says too little: waiting for a link, or a broken download */}
                    {reason === "failed" && <CatalogTag catalog={DOWNLOAD_STATE_CATALOG} value={row.state} style={noMargin} />}
                </Space>
            ),
        },
        shared.length > 0 && {
            title: "Anime",
            dataIndex: "anime_id",
            ellipsis: true,
            render: animeId => {
                if (animeId === null) {
                    return <Tooltip title="Every anime of this folder starts after this episode (see the offsets)"><Text type="secondary">None</Text></Tooltip>;
                }
                const name = titles.get(animeId) ?? `Anime ${animeId}`;
                return animeId === id || !titles.has(animeId) ? name : (
                    <Link
                        onClick={event => {
                            // The row opens its download
                            event.stopPropagation();
                            openDetail({ type: "season_folder", tracker, id: animeId });
                        }}
                    >
                        {name}
                    </Link>
                );
            },
        },
        isAdmin && {
            title: "",
            key: "action",
            width: 130,
            align: "right",
            render: (_, row) => ["failed", "cancelled", "file_missing"].includes(row.reason) && (
                <Button
                    size="small"
                    icon={<ReloadOutlined />}
                    onClick={event => {
                        event.stopPropagation();
                        onRetry(row);
                    }}
                >
                    {row.reason === "file_missing" ? "Redownload" : "Retry"}
                </Button>
            ),
        },
    ].filter(Boolean);

    return (
        <Space orientation="vertical" size={8} style={{ width: "100%" }}>
            <div style={{ display: "flex", flexWrap: "wrap", alignItems: "center", gap: 8 }}>
                {missing.count > 0
                    ? <Tag color="orange" style={noMargin}>{missing.count} missing</Tag>
                    : <Tag color="success" icon={<CheckCircleOutlined />} style={noMargin}>None missing</Tag>}
                {folder !== null && missing.first !== null && (
                    <Text type="secondary">
                        {missing.first === missing.last
                            ? `The folder has only episode ${missing.first}.`
                            : `The first episode of the folder is ${missing.first}, the last one ${missing.last}.`}
                    </Text>
                )}
            </div>
            {!missing.disk_read && (
                <Alert
                    type="warning"
                    showIcon
                    title="The library could not be read"
                    description={`This comes from the downloads only: files that are gone, or added by hand, are not seen.${isAdmin ? " \"Download missing\" is back when the library is." : ""}`}
                />
            )}
            {rows.length > 0 && (
                <Table
                    size="small"
                    rowKey="episodes"
                    columns={columns}
                    dataSource={rows}
                    scroll={{ x: shared.length > 0 ? 720 : 500 }}
                    pagination={{ pageSize: 10, size: "small", hideOnSinglePage: true, showSizeChanger: false }}
                    onRow={row => row.download_id === null ? {} : {
                        onClick: () => openDetail({ type: "download", id: row.download_id }),
                        style: { cursor: "pointer" },
                    }}
                />
            )}
            {notOut.length > 0 && (
                <Text type="secondary">
                    Not out yet, or not found: {notOut.map(row => row.episodes).join(", ")}. The list does not say that the
                    anime has finished airing, so they are not counted.
                </Text>
            )}
            {canLook && own + ownNotOut > 0 && (
                // Another count: the last search is out of date, start again without it
                <DownloadMissing key={`${own}-${ownNotOut}`} tracker={tracker} id={id} folder={folder} count={own} returnTo={returnTo} onStale={onReload} />
            )}
            {canLook && ofOthers > 0 && (
                <Text type="secondary">
                    {ofOthers} never downloaded belong to other anime of this folder: open their season folder to download them.
                </Text>
            )}
            {canLook && ofNobody > 0 && (
                <Text type="secondary">
                    {ofNobody} never downloaded come before the first episode the offset gives to {shared.length > 0 ? "these anime" : "this anime"}:
                    "Download missing" cannot tell which page has them.
                </Text>
            )}
        </Space>
    );
}
