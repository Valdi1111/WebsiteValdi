import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { findSeasonFolder } from "@AnimeBundle/components/season-folders/findSeasonFolder";
import { errorDetail, formatOffset } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { FolderOutlined, LinkOutlined, SearchOutlined } from "@ant-design/icons";
import { Flex, Select, Spin, Tag, Typography } from "antd";
import React from "react";

const { Text } = Typography;

// Milliseconds between the last key typed and the search request
const SEARCH_DELAY = 300;

/**
 * Labels of the list media types (same values as the list anime table)
 */
const MEDIA_TYPE_LABELS = {
    tv: "TV",
    ova: "OVA",
    movie: "Movie",
    special: "Special",
    ona: "ONA",
    music: "Music",
    cm: "CM",
    pv: "PV",
    tv_special: "TV Special",
    unknown: "Unknown",
};

function toAnimeId(digits) {
    const id = Number.parseInt(digits, 10);
    return Number.isSafeInteger(id) && id > 0 ? id : null;
}

/**
 * What the typed text asks for. A tracker url is searched by its id (the server never receives a url) and only that
 * id is shown; digits are searched as they are (the server matches the exact id, and titles containing them); any
 * other text is a title search.
 *
 * @returns {{query: string, directId: ?number, isUrl: boolean, foreignUrl: boolean}} directId: the id the text points
 *          to (url or digits); foreignUrl: a url that is not an anime url of this tracker (nothing is searched)
 */
function readInput(text, trackerConfig) {
    const trimmed = (text ?? "").trim();
    const urlMatch = trimmed.match(trackerConfig.animeUrlPattern);
    if (urlMatch) {
        return { query: urlMatch[1], directId: toAnimeId(urlMatch[1]), isUrl: true, foreignUrl: false };
    }
    if (/^\d+$/.test(trimmed)) {
        return { query: trimmed, directId: toAnimeId(trimmed), isUrl: false, foreignUrl: false };
    }
    const foreignUrl = /^https?:\/\//i.test(trimmed);
    return { query: foreignUrl ? "" : trimmed, directId: null, isUrl: false, foreignUrl };
}

/**
 * Whether the entry already has a season folder (undefined: unknown, the lookup failed)
 */
function hasFolder(entry) {
    return entry.folder !== null && entry.folder !== undefined;
}

/**
 * One anime by its exact id, for an id the search did not return (a pasted url, a typed id, a prefilled value): the
 * search matches titles too and stops at 20 results, so a short id may be left out. Answers its list entry when the
 * list has it, otherwise {id, manual: true, notInList}, both with the folder and the offset of its season folder.
 * Never rejects: what could not be read stays unknown (notInList false, folder undefined), and the server still
 * refuses a second season folder.
 */
function resolveAnime(api, tracker, id) {
    const listEntry = api.listAnime().getId(tracker, id)
        .then(res => res.data, err => err?.response?.status === 404 ? null : undefined);
    const seasonFolder = findSeasonFolder(api, tracker, id).catch(() => undefined);
    return Promise.all([listEntry, seasonFolder]).then(([entry, season]) => {
        const folderFields = {
            folder: season === undefined ? undefined : (season?.folder ?? null),
            episode_offset: season?.episode_offset ?? null,
        };
        return entry
            ? {
                id,
                title: entry.title,
                title_en: entry.title_en,
                media_type: entry.media_type,
                num_episodes: entry.num_episodes,
                ...folderFields,
            }
            : { id, manual: true, notInList: entry === null, ...folderFields };
    });
}

/**
 * One option of the dropdown: a list anime (title, English title, media type, episodes, id and its season folder,
 * if it has one), or the id of a pasted url/typed id that the list does not have.
 */
function AnimeOption({ entry, trackerConfig }) {
    const englishTitle = entry.title_en && entry.title_en !== entry.title ? entry.title_en : null;
    return (
        <Flex vertical gap={2} style={{ whiteSpace: "normal" }}>
            {entry.manual ? (
                <>
                    <Text strong disabled={hasFolder(entry)}><LinkOutlined /> Use {trackerConfig.label} id {entry.id}</Text>
                    <Text type="secondary" style={{ fontSize: 12 }}>
                        {entry.notInList
                            ? `Not in the cached ${trackerConfig.label} list: the title is read from ${trackerConfig.label}.`
                            : `The title is read from ${trackerConfig.label}.`}
                    </Text>
                </>
            ) : (
                <>
                    <Flex justify="space-between" align="baseline" gap={8}>
                        <Text strong disabled={hasFolder(entry)}>{entry.title}</Text>
                        <Text type="secondary" style={{ flexShrink: 0 }}>#{entry.id}</Text>
                    </Flex>
                    {englishTitle && <Text type="secondary" style={{ fontSize: 12 }}>{englishTitle}</Text>}
                    <Flex wrap gap={4} align="center">
                        <Tag style={{ marginInlineEnd: 0 }}>{MEDIA_TYPE_LABELS[entry.media_type] ?? entry.media_type}</Tag>
                        {entry.num_episodes > 0 && <Tag style={{ marginInlineEnd: 0 }}>{entry.num_episodes} ep.</Tag>}
                    </Flex>
                </>
            )}
            {hasFolder(entry) && (
                <>
                    <Flex>
                        <Tag color="gold" icon={<FolderOutlined />} style={{ marginInlineEnd: 0 }}>
                            {entry.folder} (offset {formatOffset(entry.episode_offset ?? 0)})
                        </Tag>
                    </Flex>
                    <Text type="secondary" style={{ fontSize: 12 }}>
                        Already has a season folder: edit it from the season folders table.
                    </Text>
                </>
            )}
        </Flex>
    );
}

/**
 * The anime of a new season folder, as a form control whose value is the numeric anime id.
 *
 * Typing searches the tracker's cached anime list on the server (debounced: by title, English title, or id when the
 * text is all digits; at most 20 results). Pasting an anime url of the tracker, or typing an id, points to one anime:
 * when the search did not return that id (it is not in the list, or it fell outside the 20 results), the id is
 * looked up exactly (its list entry and its season folder) and offered as its own option: the list entry when the
 * list has it, otherwise "Use <tracker> id N", for anime that are not in the list. A url shows only that anime.
 * Anime that already have a season folder are shown with their folder and disabled: a second season folder can never
 * be created for them (the server refuses it with "association_exists" anyway).
 *
 * A prefilled id (a value the user did not pick here) is looked up the same way to show its title; when the list
 * does not have it, the field shows the tracker and the id.
 *
 * @param {string} tracker the tracker whose list is searched
 * @param {Object} trackerConfig its TRACKER_CATALOG entry (url pattern, labels)
 * @param {?number} value the anime id (Form.Item)
 * @param {(id: ?number) => void} onChange (Form.Item)
 */
export default function AnimeSearchSelect({ tracker, trackerConfig, value, onChange, ...selectProps }) {
    const api = useBackendApi();
    const [searchText, setSearchText] = React.useState("");
    // {query, items}: the answer of the last search, for the query it was sent for
    const [results, setResults] = React.useState(null);
    // {query, message}
    const [error, setError] = React.useState(null);
    const [loading, setLoading] = React.useState(false);
    // The entry of the current value: kept here because the options change with every search
    const [selected, setSelected] = React.useState(null);
    // {id, entry}: the last id looked up exactly (the tracker never changes: the dialog gives each tracker its own
    // instance)
    const [direct, setDirect] = React.useState(null);

    // Only the answer of the latest search is kept: a late answer never replaces a newer one
    const sequence = React.useRef(0);

    const input = readInput(searchText, trackerConfig);
    const { query } = input;

    React.useEffect(() => {
        const id = ++sequence.current;
        if (query === "") {
            setLoading(false);
            return undefined;
        }
        setLoading(true);
        const timer = setTimeout(() => {
            api.listAnime().search(tracker, query)
                .then(res => {
                    if (id === sequence.current) {
                        setResults({ query, items: res.data?.results ?? [] });
                        setError(null);
                    }
                })
                .catch(err => {
                    if (id === sequence.current) {
                        setResults(null);
                        setError({ query, message: errorDetail(err, "The search failed.") });
                    }
                })
                .finally(() => {
                    if (id === sequence.current) {
                        setLoading(false);
                    }
                });
        }, SEARCH_DELAY);
        return () => clearTimeout(timer);
    }, [api, tracker, query]);

    // A prefilled value: its exact lookup gives the label (it always answers, which stops the lookup)
    React.useEffect(() => {
        if (!Number.isInteger(value) || selected?.id === value) {
            return undefined;
        }
        let active = true;
        resolveAnime(api, tracker, value).then(entry => {
            if (active) {
                setSelected(entry);
            }
        });
        return () => {
            active = false;
        };
    }, [api, tracker, value, selected]);

    // The search of the current text answered (successfully or not): stale results are never shown
    const answered = query !== "" && !loading && (results?.query === query || error?.query === query);
    const items = answered && results?.query === query ? results.items : [];
    // A url points to one anime: the other matches of its digits are noise
    const visible = input.isUrl ? items.filter(entry => entry.id === input.directId) : items;

    // The id the text points to, when the search did not return it: looked up exactly, then offered on its own
    const directId = answered && input.directId !== null && !visible.some(entry => entry.id === input.directId)
        ? input.directId
        : null;
    const directEntry = directId !== null && direct?.id === directId ? direct.entry : null;
    React.useEffect(() => {
        if (directId === null || direct?.id === directId) {
            return undefined;
        }
        let active = true;
        resolveAnime(api, tracker, directId).then(entry => {
            if (active) {
                setDirect({ id: directId, entry });
            }
        });
        return () => {
            active = false;
        };
    }, [api, tracker, directId, direct]);
    const resolvingDirect = directId !== null && directEntry === null;

    const options = visible.map(entry => ({
        value: entry.id,
        label: entry.title,
        disabled: hasFolder(entry),
        entry,
    }));
    if (directEntry !== null) {
        options.unshift({
            value: directEntry.id,
            label: directEntry.title ?? `${trackerConfig.label} id ${directEntry.id}`,
            disabled: hasFolder(directEntry),
            entry: directEntry,
        });
    }

    let notFoundContent;
    if (loading || resolvingDirect) {
        notFoundContent = <Flex justify="center" style={{ padding: 8 }}><Spin size="small" /></Flex>;
    } else if (input.foreignUrl) {
        notFoundContent = `Not a ${trackerConfig.label} anime url (${trackerConfig.animePlaceholder}).`;
    } else if (query === "") {
        notFoundContent = `Type a title, or paste a ${trackerConfig.label} url or id.`;
    } else if (error?.query === query) {
        notFoundContent = <Text type="danger">{error.message}</Text>;
    } else {
        notFoundContent = `No anime of the cached ${trackerConfig.label} list matches.`;
    }

    return (
        <Select
            {...selectProps}
            value={value}
            onChange={(id, option) => {
                setSelected(option?.entry ?? null);
                setSearchText("");
                onChange?.(id ?? null);
            }}
            showSearch={{
                searchValue: searchText,
                onSearch: setSearchText,
                // The server filters: the options match the title, the English title or the id
                filterOption: false,
            }}
            options={options}
            optionRender={option => <AnimeOption entry={option.data.entry} trackerConfig={trackerConfig} />}
            labelRender={({ value: id }) => selected?.id === id && selected.title
                ? `${selected.title} (#${id})`
                : `${trackerConfig.label} id ${id}`}
            notFoundContent={notFoundContent}
            prefix={<SearchOutlined />}
            placeholder={`Search the ${trackerConfig.label} list by title, or paste a url or an id`}
            allowClear
            listHeight={400}
            style={{ width: "100%" }}
        />
    );
}
