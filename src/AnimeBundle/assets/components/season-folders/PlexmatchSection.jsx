import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import { useTracker } from "@AnimeBundle/components/TrackerContext";
import { normalizeFolder } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import {
    CheckOutlined,
    ExclamationCircleOutlined,
    MinusCircleOutlined,
    PlusCircleOutlined,
    StarFilled,
    StopOutlined,
    SwapOutlined,
} from "@ant-design/icons";
import { Alert, Button, Checkbox, Col, Descriptions, Divider, Form, Input, Row, Space, Spin, Switch, Tag, Tooltip, Typography, theme } from "antd";
import React from "react";

const { Text, Link } = Typography;

/**
 * The ".plexmatch" part of the season folder create/edit dialog. When a season folder is created or edited, the
 * server can also write "<series folder>/.plexmatch" (the parent of the season folder) with "Title: <title of
 * season 1>", so that Plex matches the whole series. Season 1 is found on the tracker following prequels and parents,
 * unless the user already mapped a "Stagione 1" folder of the same series (that mapping wins).
 *
 * Everything is shown as the server previewed it: the path, the existing file and its content, the proposed content,
 * the action, and the chain of anime followed to find season 1. An existing file with other content is replaced only
 * when the user ticks "Replace the existing .plexmatch".
 *
 * The three inputs (write, title, replace) are owned by the dialog: they are part of the request body of both the
 * preview and the execution, so the fingerprint of the preview covers them.
 *
 * Preview fields used here (see PlexmatchPlan and SeasonOneSuggestion on the server):
 * - plan.plexmatch: null | {folder, path, action, existing, proposed, reason}, action one of create, keep, replace,
 *   skip (no title, or writing off), unavailable (no series folder above the season folder: "reason" says why);
 * - plan.season_one: null | {tracker, chain: [{id, title, format, start_date, url}], chosen_id, title,
 *   source: association|chain|none, error}.
 */

/**
 * What happens to the ".plexmatch" (the "action" of plan.plexmatch). "keep" has two meanings, split here:
 * the file already has the proposed content, or it has other content that is left as it is.
 */
export const PLEXMATCH_ACTION_CATALOG = {
    create: {
        text: "Create",
        color: "success",
        icon: <PlusCircleOutlined />,
        description: "The file does not exist: it is created after the files are moved.",
    },
    keep: {
        text: "Keep (same content)",
        color: "default",
        icon: <CheckOutlined />,
        description: "The file already has the proposed content: nothing is written.",
    },
    keep_different: {
        text: "Keep (different)",
        color: "warning",
        icon: <ExclamationCircleOutlined />,
        description: "The file has other content and is left as it is. Tick \"Replace the existing .plexmatch\" to write the proposed content.",
    },
    replace: {
        text: "Replace",
        color: "volcano",
        icon: <SwapOutlined />,
        description: "The existing file is overwritten with the proposed content, after the files are moved.",
    },
    skip: {
        text: "Not written",
        color: "default",
        icon: <MinusCircleOutlined />,
        description: "Nothing is written: writing is turned off, or there is no title.",
    },
    unavailable: {
        text: "Unavailable",
        color: "default",
        icon: <StopOutlined />,
        description: "The season folder has no series folder above it, so there is no place for the .plexmatch.",
    },
};

/**
 * Where the suggested season 1 comes from (the "source" of plan.season_one)
 */
const SEASON_ONE_SOURCE_TEXT = {
    association: "Taken from your Stagione 1 season folder of this series.",
    chain: "Oldest TV series in the prequel chain.",
    none: "Nothing found: type the title.",
};

/**
 * Tracker formats, normalized by the server to lowercase
 */
const FORMAT_CATALOG = {
    tv: { text: "TV", color: "blue" },
    tv_short: { text: "TV short", color: "blue" },
    ona: { text: "ONA", color: "cyan" },
    ova: { text: "OVA" },
    movie: { text: "Movie" },
    special: { text: "Special" },
    tv_special: { text: "TV special" },
    music: { text: "Music" },
    cm: { text: "CM" },
    pv: { text: "PV" },
};

/**
 * Parent of the season folder, where the ".plexmatch" goes: "/Show/Stagione 2" -> "/Show", "/Show" -> "/"
 */
export function seriesFolderOf(folder) {
    const normalized = normalizeFolder(folder);
    const slash = normalized.lastIndexOf("/");
    return slash <= 0 ? "/" : normalized.slice(0, slash);
}

/**
 * Content of a ".plexmatch" without the surrounding blank space, as the server compares them
 */
function trimContent(content) {
    return content === null || content === undefined ? null : content.trim();
}

/**
 * The "Title:" line of a ".plexmatch" (Plex reads its keys case-insensitively), null when there is none
 */
function titleOf(content) {
    const match = typeof content === "string" ? content.match(/^\s*title\s*:\s*(.*?)\s*$/im) : null;
    return match ? match[1] : null;
}

/**
 * Whether the series already has a ".plexmatch" whose content differs from the proposed one
 */
export function plexmatchDiffers(plexmatch) {
    return plexmatch?.existing !== null && plexmatch?.existing !== undefined
        && plexmatch?.proposed !== null && plexmatch?.proposed !== undefined
        && trimContent(plexmatch.existing) !== trimContent(plexmatch.proposed);
}

function actionKey(plexmatch) {
    return plexmatch.action === "keep" && plexmatchDiffers(plexmatch) ? "keep_different" : plexmatch.action;
}

/**
 * Sort key of a chain entry: oldest first, unknown dates last, then by id (as the server picks the oldest)
 */
function compareNodes(a, b) {
    if ((a.start_date === null) !== (b.start_date === null)) {
        return a.start_date === null ? 1 : -1;
    }
    if (a.start_date !== b.start_date) {
        return a.start_date < b.start_date ? -1 : 1;
    }
    return a.id - b.id;
}

/**
 * The season 1 suggestion of the shown preview, or the last one received for the same anime and series folder.
 * A preview whose title was typed by hand, or the preview answered by a refused execution, may come without it:
 * the chain stays visible so another entry can still be picked.
 */
function useSeasonOne(plan) {
    const key = plan?.plexmatch
        ? `${plan.request?.tracker}:${plan.request?.tracker_id}:${plan.plexmatch.folder}`
        : null;
    const current = plan?.season_one ?? null;
    const [cached, setCached] = React.useState(null);

    React.useEffect(() => {
        if (current !== null && key !== null) {
            setCached({ key, seasonOne: current });
        }
    }, [current, key]);

    if (current !== null) {
        return current;
    }
    return cached !== null && cached.key === key ? cached.seasonOne : null;
}

/**
 * A file content in monospace, keeping its lines ("(empty file)" for an empty one). Also used by the season folder
 * details for the ".plexmatch" on disk.
 */
export function ContentBlock({ content, background, borderColor }) {
    const { token } = theme.useToken();
    return (
        <pre
            style={{
                margin: 0,
                padding: "4px 8px",
                maxHeight: 160,
                overflow: "auto",
                fontFamily: token.fontFamilyCode,
                fontSize: 12,
                whiteSpace: "pre-wrap",
                wordBreak: "break-all",
                background: background ?? token.colorFillQuaternary,
                border: `1px solid ${borderColor ?? token.colorBorderSecondary}`,
                borderRadius: token.borderRadiusSM,
            }}
        >
            {content === "" ? <Text type="secondary" italic>(empty file)</Text> : content}
        </pre>
    );
}

/**
 * Path, action, existing and proposed content of the ".plexmatch", the highlight of a different title and the
 * "replace" tick.
 *
 * @param {boolean} write whether the shown preview was asked to write the file (off: "skip" means turned off)
 */
function PlexmatchFile({ plexmatch, write, replace, onReplaceChange, replaceDisabled }) {
    const { token } = theme.useToken();
    const key = actionKey(plexmatch);
    const action = PLEXMATCH_ACTION_CATALOG[key];
    const differs = plexmatchDiffers(plexmatch);
    const existingTitle = titleOf(plexmatch.existing);
    const proposedTitle = titleOf(plexmatch.proposed);

    if (plexmatch.action === "unavailable") {
        return (
            <Alert
                type="info"
                showIcon
                title={
                    <Space size={8} wrap>
                        <Tag color={action.color} icon={action.icon} style={{ marginInlineEnd: 0 }}>{action.text}</Tag>
                        <span>No .plexmatch for this folder</span>
                    </Space>
                }
                description={plexmatch.reason ?? action.description}
            />
        );
    }

    // With writing off the server answers "skip" with the reason of a missing title: say what really happened
    const skipText = !write
        ? "Writing is turned off: the .plexmatch is not touched."
        : (plexmatch.reason ?? action?.description);

    // The existing content in red when it is overwritten; the proposed one in green when created, orange when it differs
    const existingColors = plexmatch.action === "replace"
        ? { background: token.colorErrorBg, borderColor: token.colorErrorBorder }
        : {};
    const proposedColors = plexmatch.action === "create"
        ? { background: token.colorSuccessBg, borderColor: token.colorSuccessBorder }
        : differs
            ? { background: token.colorWarningBg, borderColor: token.colorWarningBorder }
            : {};

    const items = [
        {
            key: "path",
            label: "File",
            children: <Text code copyable>{plexmatch.path}</Text>,
        },
        {
            key: "action",
            label: "Action",
            children: (
                <Space size={4} wrap>
                    <Tag color={action?.color} icon={action?.icon} style={{ marginInlineEnd: 0 }}>{action?.text ?? plexmatch.action}</Tag>
                    <Text type="secondary">
                        {plexmatch.action === "skip" ? skipText : action?.description}
                    </Text>
                </Space>
            ),
        },
        {
            key: "existing",
            label: "Existing file",
            children: plexmatch.existing === null
                ? <Text type="secondary">Does not exist.</Text>
                : (
                    <>
                        <ContentBlock content={plexmatch.existing} {...existingColors} />
                        {plexmatch.action === "replace" && (
                            <Text type="danger" style={{ fontSize: 12 }}>This content is overwritten.</Text>
                        )}
                    </>
                ),
        },
        {
            key: "proposed",
            label: "Proposed content",
            children: plexmatch.proposed === null
                ? <Text type="secondary">{write ? "Nothing: no title to write." : "Nothing: writing is turned off."}</Text>
                : <ContentBlock content={plexmatch.proposed} {...proposedColors} />,
        },
    ];

    return (
        <Space orientation="vertical" size={8} style={{ width: "100%" }}>
            <Descriptions
                bordered
                size="small"
                column={1}
                items={items}
                styles={{ label: { width: 160 } }}
            />
            {differs && (
                <Alert
                    type={plexmatch.action === "replace" ? "error" : "warning"}
                    showIcon
                    title={existingTitle !== null && existingTitle === proposedTitle
                        ? "Same title, but the existing .plexmatch has other content"
                        : "The proposed title differs from the existing one"}
                    description={
                        <Space orientation="vertical" size={4} style={{ width: "100%" }}>
                            <div>
                                <Text>Existing title: </Text>
                                {existingTitle !== null
                                    ? <Text code>{existingTitle}</Text>
                                    : <Text type="secondary">no "Title:" line</Text>}
                                <Text> → proposed: </Text>
                                <Text code mark>{proposedTitle ?? trimContent(plexmatch.proposed)}</Text>
                            </div>
                            <Text type="secondary">
                                {plexmatch.action === "replace"
                                    ? "The whole existing file is overwritten, other lines included."
                                    : "The existing file is kept unless you tick the box below."}
                            </Text>
                            <Checkbox checked={replace} disabled={replaceDisabled} onChange={e => onReplaceChange(e.target.checked)}>
                                Replace the existing .plexmatch
                            </Checkbox>
                        </Space>
                    }
                />
            )}
        </Space>
    );
}

/**
 * The anime reached on the tracker following prequels and parents, oldest first: the suggested season 1 is marked,
 * and any entry can be picked as the title.
 *
 * @param seasonOne plan.season_one
 * @param {number|null} animeId the anime of the season folder
 * @param {string} title the title typed in the dialog ("" means the suggested one)
 * @param {(title: string) => void} onPick "" picks the suggestion back
 */
function SeasonOneChain({ seasonOne, animeId, title, onPick, disabled }) {
    const { token } = theme.useToken();
    const { trackerConfig } = useTracker();
    const config = TRACKER_CATALOG[seasonOne.tracker] ?? trackerConfig;

    const chain = React.useMemo(() => [...(seasonOne.chain ?? [])].sort(compareNodes), [seasonOne]);
    const chosen = chain.find(node => node.id === seasonOne.chosen_id) ?? null;
    const typed = title.trim();

    // The entry whose title goes in the file: the suggestion when nothing is typed, else the one matching the title
    const inUse = node => typed === ""
        ? node.id === seasonOne.chosen_id
        : node.title === typed;

    const sourceText = seasonOne.source === "chain" && chosen?.format === "ona"
        ? "Oldest ONA in the prequel chain (it has no TV series)."
        : (SEASON_ONE_SOURCE_TEXT[seasonOne.source] ?? seasonOne.source);

    return (
        <Space orientation="vertical" size={6} style={{ width: "100%" }}>
            <div>
                <Text strong>Suggested season 1: </Text>
                {seasonOne.chosen_id !== null ? (
                    <>
                        <Link href={chosen?.url ?? config.buildAnimeUrl(seasonOne.chosen_id)} target="_blank" rel="noreferrer">
                            {seasonOne.title ?? chosen?.title ?? `#${seasonOne.chosen_id}`}
                        </Link>
                        <Text type="secondary"> (#{seasonOne.chosen_id}). {sourceText}</Text>
                        {chosen === null && chain.length > 0 && (
                            <Text type="secondary"> It is not in the chain below.</Text>
                        )}
                    </>
                ) : (
                    <Text type="warning">{sourceText}</Text>
                )}
            </div>

            {seasonOne.error && (
                <Alert
                    type="warning"
                    showIcon
                    title={`${config.label} could not be read completely: the chain may be incomplete`}
                    description={seasonOne.error}
                />
            )}

            {chain.length > 0 && (
                <>
                    <Text type="secondary">
                        {chain.length} anime reached on {config.label} following prequels and parents, oldest first.
                        Only TV series (or ONAs, when there is no TV series) can be suggested.
                    </Text>
                    <div style={{ border: `1px solid ${token.colorBorderSecondary}`, borderRadius: token.borderRadius }}>
                        {chain.map((node, index) => {
                            const format = FORMAT_CATALOG[node.format];
                            const isChosen = node.id === seasonOne.chosen_id;
                            const used = inUse(node);
                            return (
                                <div
                                    key={node.id}
                                    style={{
                                        display: "flex",
                                        alignItems: "center",
                                        gap: 8,
                                        flexWrap: "wrap",
                                        padding: "4px 8px",
                                        borderTop: index > 0 ? `1px solid ${token.colorBorderSecondary}` : undefined,
                                        background: used ? token.colorPrimaryBg : undefined,
                                    }}
                                >
                                    {/* Flex with a gap: antd 6 tags have no margin, the title would touch them */}
                                    <div style={{ flex: "1 1 260px", minWidth: 0, wordBreak: "break-word", display: "flex", alignItems: "center", gap: 6, flexWrap: "wrap" }}>
                                        {isChosen && (
                                            <Tag color="gold" icon={<StarFilled />}>Season 1</Tag>
                                        )}
                                        {node.id === animeId && <Tag>This anime</Tag>}
                                        <Link href={node.url} target="_blank" rel="noreferrer" strong={used}>
                                            {node.title}
                                        </Link>
                                    </div>
                                    <Tag color={format?.color} style={{ marginInlineEnd: 0 }}>
                                        {format?.text ?? (node.format ? node.format.toUpperCase() : "Unknown format")}
                                    </Tag>
                                    <Text type="secondary" style={{ width: 90, fontSize: 12 }}>
                                        {node.start_date ?? "no date"}
                                    </Text>
                                    <div style={{ width: 120, textAlign: "end" }}>
                                        {used ? (
                                            <Text type="secondary" style={{ fontSize: 12 }}><CheckOutlined /> In use</Text>
                                        ) : (
                                            <Tooltip title={isChosen ? "Clear the title: the suggested one is used" : "Write this title in the .plexmatch"}>
                                                <Button
                                                    size="small"
                                                    type="link"
                                                    disabled={disabled}
                                                    onClick={() => onPick(isChosen ? "" : node.title)}
                                                >
                                                    {isChosen ? "Use suggested" : "Use this title"}
                                                </Button>
                                            </Tooltip>
                                        )}
                                    </div>
                                </div>
                            );
                        })}
                    </div>
                </>
            )}
        </Space>
    );
}

/**
 * The ".plexmatch" section of the dialog: the controls are always there, the file and the chain come from the shown
 * preview (dimmed while it does not match the inputs).
 *
 * @param preview the useReorganizationPreview() result
 * @param {number|null} animeId the anime of the season folder
 * @param {{write: boolean, title: string, replace: boolean}} value the inputs, as sent with the request
 * @param {(write: boolean) => void} onWriteChange
 * @param {(title: string) => void} onTitleChange "" means the suggested title
 * @param {(replace: boolean) => void} onReplaceChange
 */
export default function PlexmatchSection({ preview, animeId, value, onWriteChange, onTitleChange, onReplaceChange }) {
    const { requestKey, shown, plan, fresh, loading } = preview;
    const plexmatch = plan?.plexmatch ?? null;
    const seasonOne = useSeasonOne(plan);
    const unavailable = fresh && plexmatch?.action === "unavailable";

    const placeholder = seasonOne?.title
        ?? (seasonOne?.source === "none" ? "Nothing found: type the title of season 1" : "Title of season 1 (suggested from the tracker)");

    let details;
    if (plexmatch !== null) {
        details = (
            <Space orientation="vertical" size={12} style={{ width: "100%", opacity: fresh ? 1 : 0.6 }}>
                <PlexmatchFile
                    plexmatch={plexmatch}
                    write={shown?.request?.plexmatch_write !== false}
                    replace={value.replace}
                    onReplaceChange={onReplaceChange}
                    replaceDisabled={!value.write || !fresh}
                />
                {value.write && plexmatch.action !== "unavailable" && seasonOne !== null && (
                    <SeasonOneChain
                        seasonOne={seasonOne}
                        animeId={animeId}
                        title={value.title}
                        onPick={onTitleChange}
                        disabled={unavailable}
                    />
                )}
            </Space>
        );
    } else if (requestKey === null) {
        details = <Text type="secondary">Choose the folder to see the .plexmatch of the series.</Text>;
    } else if (loading) {
        details = <Space size={8}><Spin size="small" /><Text type="secondary">Looking up the .plexmatch and season 1...</Text></Space>;
    } else {
        details = <Text type="secondary">The .plexmatch is shown with the preview.</Text>;
    }

    return (
        <>
            <Divider titlePlacement="start" style={{ marginTop: 0 }}>.plexmatch</Divider>
            <Row gutter={16}>
                <Col xs={24} md={6}>
                    <Form.Item
                        label="Write .plexmatch"
                        extra="In the series folder (the parent of the season folder), so Plex matches the series."
                    >
                        <Switch checked={value.write} onChange={onWriteChange} />
                    </Form.Item>
                </Col>
                <Col xs={24} md={18}>
                    <Form.Item
                        label="Title"
                        extra={value.title.trim() === ""
                            ? "Empty: the suggested title of season 1 is used."
                            : "Typed by hand: clear it to use the suggested title of season 1."}
                    >
                        <Input
                            value={value.title}
                            onChange={e => onTitleChange(e.target.value)}
                            placeholder={placeholder}
                            maxLength={200}
                            allowClear
                            disabled={!value.write || unavailable}
                        />
                    </Form.Item>
                </Col>
            </Row>
            <div style={{ marginBottom: 24 }}>{details}</div>
        </>
    );
}
