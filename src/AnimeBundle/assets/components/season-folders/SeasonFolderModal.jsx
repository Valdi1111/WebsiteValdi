import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { useTracker } from "@AnimeBundle/components/TrackerContext";
import { TRACKER_CATALOG } from "@AnimeBundle/components/TrackerConstants";
import ExternalTitleLink from "@AnimeBundle/components/ExternalTitleLink";
import AnimeSearchSelect from "@AnimeBundle/components/season-folders/AnimeSearchSelect";
import PlexmatchSection from "@AnimeBundle/components/season-folders/PlexmatchSection";
import SeasonFolderPathInput from "@AnimeBundle/components/season-folders/SeasonFolderPathInput";
import SeasonFolderSuggestions from "@AnimeBundle/components/season-folders/SeasonFolderSuggestions";
import {
    ReorganizationDrawer,
    ReorganizationPreview,
    seriesFolderOf,
    useReorganizationApply,
    useReorganizationPreview,
} from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { FILMS_LIBRARY, LIBRARY_CATALOG, SERIES_LIBRARY } from "@AnimeBundle/components/libraryPaths";
import { Checkbox, Col, Divider, Form, InputNumber, Radio, Row } from "antd";
import React from "react";

const MAX_OFFSET = 10000;

// The ".plexmatch" inputs when the dialog opens: written, with the suggested title, never replacing an existing file
const PLEXMATCH_DEFAULTS = { write: true, title: "" };

/**
 * Create or edit a season folder: the anime (create only), the folder and the episode offset, with the server
 * preview of what happens to every download of the anime, reloaded whenever the inputs change. "Apply" executes
 * exactly the preview shown (its fingerprint), and only when it matches the inputs and has no blocking error.
 *
 * When creating, the anime is searched by title in the cached list of the tracker, or given by pasting its tracker
 * url or typing its id (see AnimeSearchSelect). There is only one season folder per anime: list anime that already
 * have one are shown with it and cannot be picked; for an id the list does not have, the preview reports the
 * existing one ("association_exists") and Apply stays disabled.
 *
 * The tracker is the one selected in the page (TrackerContext), unless `tracker` is given: a download opens the
 * dialog for its trigger tracker, which may differ from the selected one.
 *
 * The folder is chosen in the library tree or typed (see SeasonFolderPathInput): a folder that does not exist yet is
 * created by the operation, with every missing parent, and the preview lists them ("Will be created"), setting a new
 * series folder apart since it may be a typo. Both ways give the same normalized path to the same request.
 *
 * Under the folder and the offset, once the anime is known (create: once it is chosen), the server suggests folders
 * with their offset, grouped by series folder: continue an existing season folder after its episodes, use an empty
 * one, start a new season or a new series (see SeasonFolderSuggestions). A click fills both fields, and clears their
 * validation errors; nothing is filled without a click, so a pre-filled dialog keeps its values, and the preview
 * reloads as for any input. They are loaded again only when the tracker or the anime changes. The preview warns
 * ("episode_overlap") when the episode numbers of the anime are already used in the folder.
 *
 * The same request also covers the ".plexmatch" of the series folder (see PlexmatchSection): whether it is written,
 * its title (empty: the suggested title of season 1) and whether an existing file with other content is replaced.
 * The replace tick belongs to one anime and one series folder: changing either, or turning writing off, clears it.
 * A title typed or picked for one anime is cleared when another anime is entered (create only).
 *
 * An edit that changes the folder or the offset lists the video files without a record of the current folder, with a
 * tick on the ones that move and are renumbered with the season. The server ticks the ones of the anime; from the first
 * tick the user changes, the choice is the user's, also when the folder or the offset changes again.
 *
 * Two libraries (when the films library exists, ANIME_FILM_FOLDER): "Series library" (the folders above, with the
 * temp folder) or "Films library" (one "Title (Year)" folder per film). The choice is shown when the suggestions say
 * there is a films library, or when the season folder is already in it. In the films library there is no offset (0)
 * and no ".plexmatch" (Plex finds a film by its folder name), the folder is chosen in the films library tree, the
 * suggestion is the "Title (Year)" folder of the anime, and "Film in parts" names the files "<name>_part<N>" so that
 * Plex joins them. A new season folder starts on the library the suggestions give (a movie on the tracker: films),
 * unless the user or the caller picked one already; the folder is then filled with the film folder when empty.
 *
 * The dialog can open pre-filled with a proposed folder and offset (the library check proposes the season folder
 * that explains the files on disk): `initialFolder`, `initialOffset`, `initialLibrary` and `initialParts` replace the
 * initial values of the form, in create and in edit mode alike. They are only a starting point: the preview is loaded for them as for any input,
 * nothing is applied without "Apply", and both can still be changed. Without them the dialog opens as always (edit:
 * the folder and offset of the season folder; create: no folder, offset 0).
 *
 * The props are read when the dialog opens (the form is built then): set them before `open` becomes true.
 *
 * @param {Object|null} season the season folder to edit ({id, folder, episode_offset}), null to create one
 * @param {?string} tracker the tracker of the anime; null (default) for the one selected in the page
 * @param {?number} initialAnimeId create only: the anime the dialog opens with (it can still be changed)
 * @param {?string} initialFolder the folder the dialog opens with instead of the default (null: the default)
 * @param {?number} initialOffset the episode offset the dialog opens with instead of the default (null: the default;
 *        0 is a value, not "none")
 * @param {?string} initialLibrary the library the dialog opens with ("series" or "films"; null: the default)
 * @param {?boolean} initialParts whether it opens as a film in parts (null: the default)
 * @param {() => void} onApplied after a successful execution (the modal closes itself)
 * @param {() => void} onFailed after a failed execution (an operation may be left waiting for its recovery)
 */
export default function SeasonFolderModal({
    open,
    setOpen,
    season = null,
    tracker: trackerProp = null,
    initialAnimeId = null,
    initialFolder = null,
    initialOffset = null,
    initialLibrary = null,
    initialParts = null,
    onApplied,
    onFailed,
}) {
    const isEdit = season !== null;
    const context = useTracker();
    // Every request and label of the dialog uses this tracker
    const tracker = trackerProp ?? context.tracker;
    const trackerConfig = TRACKER_CATALOG[tracker] ?? context.trackerConfig;
    const api = useBackendApi();
    const [form] = Form.useForm();

    const anime = Form.useWatch("anime", form);
    const folder = Form.useWatch("folder", form);
    const offset = Form.useWatch("episode_offset", form);
    const library = Form.useWatch("library", form) ?? SERIES_LIBRARY;
    const parts = Form.useWatch("parts", form) ?? false;
    const isFilm = library === FILMS_LIBRARY;
    const animeId = isEdit ? season.id : (Number.isInteger(anime) && anime > 0 ? anime : null);

    // The suggestions of the current anime: they say whether there is a films library and where a new one starts
    const [suggestions, setSuggestions] = React.useState(null);
    const filmsEnabled = Boolean(suggestions?.films_enabled) || isFilm || season?.library === FILMS_LIBRARY;
    // The library chosen by the user or the caller: the suggestions never override it
    const [libraryChosen, setLibraryChosen] = React.useState(false);
    // The film folder the dialog filled by itself (null: none, or the user changed it): it follows the anime
    const autoFolder = React.useRef(null);
    const onSuggestionsLoaded = React.useCallback(data => {
        setSuggestions(data);
        if (isEdit || !data) {
            return;
        }
        const callerChose = libraryChosen || (initialLibrary !== null && initialLibrary !== undefined);
        const startOnFilms = data.films_enabled && data.library === FILMS_LIBRARY;
        const library = callerChose ? form.getFieldValue("library") : (startOnFilms ? FILMS_LIBRARY : SERIES_LIBRARY);
        const fields = callerChose ? [] : [
            { name: "library", value: library },
            { name: "parts", value: startOnFilms ? Boolean(data.film?.parts) : false },
        ];
        const folder = form.getFieldValue("folder");
        const folderIsAuto = autoFolder.current !== null && folder === autoFolder.current;
        if (library === FILMS_LIBRARY && data.film && (!folder || folderIsAuto)) {
            // The film folder of this anime (also replacing the one filled for the anime chosen before)
            fields.push({ name: "folder", value: data.film.folder, errors: [] }, { name: "episode_offset", value: 0 });
            autoFolder.current = data.film.folder;
        } else if (folderIsAuto) {
            // Another anime that is no film: the folder filled for the previous one goes
            fields.push({ name: "folder", value: undefined, errors: [] });
            autoFolder.current = null;
        }
        form.setFields(fields);
    }, [form, isEdit, libraryChosen, initialLibrary]);

    const [plexmatch, setPlexmatch] = React.useState(PLEXMATCH_DEFAULTS);
    // The last anime the title was kept for: a title typed before the anime is chosen is kept, one typed for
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
    // The files without a record to take along (edit only), by name: null until the user changes a tick
    const [unownedFiles, setUnownedFiles] = React.useState(null);

    // Body of the preview and of the execution; null while the inputs are incomplete or out of range
    const request = React.useMemo(() => {
        // A film has no offset
        const sentOffset = isFilm ? 0 : offset;
        if (!open || !animeId || !folder || !Number.isInteger(sentOffset) || Math.abs(sentOffset) > MAX_OFFSET) {
            return null;
        }
        // Sent in the preview and in the execution alike, so the fingerprint covers them; films have no .plexmatch
        const fields = {
            library,
            parts: isFilm && parts,
            plexmatch_write: !isFilm && plexmatch.write,
            plexmatch_title: isFilm ? null : (plexmatch.title.trim() || null),
            plexmatch_replace: !isFilm && plexmatchReplace,
        };
        return isEdit
            ? { folder, episode_offset: sentOffset, unowned_files: unownedFiles, ...fields }
            : { id: animeId, folder, episode_offset: sentOffset, ...fields };
    }, [open, isEdit, animeId, folder, offset, library, isFilm, parts, plexmatch, plexmatchReplace, unownedFiles]);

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

    const initialValues = React.useMemo(() => {
        // Without a pre-fill the values are exactly the usual ones; with one, only the given fields change
        const values = isEdit
            ? { folder: season.folder, episode_offset: season.episode_offset ?? 0, library: season.library ?? SERIES_LIBRARY, parts: Boolean(season.parts) }
            : { anime: initialAnimeId ?? undefined, episode_offset: 0, library: SERIES_LIBRARY, parts: false };
        if (initialFolder !== null && initialFolder !== undefined && initialFolder !== "") {
            values.folder = initialFolder;
        }
        if (Number.isInteger(initialOffset)) {
            values.episode_offset = initialOffset;
        }
        if (initialLibrary === SERIES_LIBRARY || initialLibrary === FILMS_LIBRARY) {
            values.library = initialLibrary;
        }
        if (typeof initialParts === "boolean") {
            values.parts = initialParts;
        }
        return values;
    }, [isEdit, season, initialAnimeId, initialFolder, initialOffset, initialLibrary, initialParts]);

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
                setUnownedFiles(null);
                setSuggestions(null);
                setLibraryChosen(false);
                autoFolder.current = null;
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
                        label={`Anime (${trackerConfig.label})`}
                        name="anime"
                        rules={[{ required: true, message: "Please choose the anime." }]}
                        extra={animeId ? (
                            <ExternalTitleLink
                                key={`${tracker}:${animeId}`}
                                id={animeId}
                                url={trackerConfig.buildAnimeUrl(animeId)}
                                fetchTitle={() => api.tracker().animeTitle(tracker, animeId)}
                            />
                        ) : null}
                    >
                        <AnimeSearchSelect
                            key={tracker}
                            tracker={tracker}
                            trackerConfig={trackerConfig}
                            autoFocus
                        />
                    </Form.Item>
                )}
                <Form.Item
                    label="Library"
                    name="library"
                    hidden={!filmsEnabled}
                    extra={isFilm
                        ? "One \"Title (Year)\" folder per film: Plex finds the film by the folder name. No offset, no .plexmatch."
                        : undefined}
                >
                    <Radio.Group
                        optionType="button"
                        options={[SERIES_LIBRARY, FILMS_LIBRARY].map(value => ({ value, label: LIBRARY_CATALOG[value].label }))}
                        onChange={event => {
                            setLibraryChosen(true);
                            // Switching to films: the film folder the suggestions give when no folder is chosen, and
                            // "Film in parts" as they suggest it (a film with several downloads), unless already ticked.
                            // Back to series: the film folder filled by the dialog goes
                            const folder = form.getFieldValue("folder");
                            if (event.target.value === FILMS_LIBRARY && suggestions?.film) {
                                const fields = [];
                                if (!folder) {
                                    fields.push({ name: "folder", value: suggestions.film.folder, errors: [] });
                                    autoFolder.current = suggestions.film.folder;
                                }
                                if (!form.getFieldValue("parts") && suggestions.film.parts) {
                                    fields.push({ name: "parts", value: true });
                                }
                                form.setFields(fields);
                            } else if (event.target.value === SERIES_LIBRARY && autoFolder.current !== null && folder === autoFolder.current) {
                                form.setFields([{ name: "folder", value: undefined, errors: [] }]);
                                autoFolder.current = null;
                            }
                        }}
                    />
                </Form.Item>
                <Row gutter={16}>
                    <Col xs={24} md={16}>
                        <Form.Item
                            label={isFilm ? "Film folder" : "Folder"}
                            name="folder"
                            rules={[{ required: true, message: isFilm ? "Please input the film folder." : "Please input season folder." }]}
                        >
                            {/* Another library is another tree: the picker starts again */}
                            <SeasonFolderPathInput key={library} apiUrl={isFilm ? api.fmFilmUrl() : api.fmUrl()} />
                        </Form.Item>
                    </Col>
                    <Col xs={24} md={8}>
                        <Form.Item
                            label="Episode offset"
                            name="episode_offset"
                            hidden={isFilm}
                            extra="Provider episode N becomes episode N + offset."
                            rules={[{ required: !isFilm, message: "Please input the episode offset (0 for none)." }]}
                        >
                            <InputNumber precision={0} min={-MAX_OFFSET} max={MAX_OFFSET} style={{ width: "100%" }} />
                        </Form.Item>
                        <Form.Item
                            label="Parts"
                            name="parts"
                            valuePropName="checked"
                            hidden={!isFilm}
                            extra='The provider split the film in several episodes: each file is named "<name>_part<N>" so that Plex joins them.'
                        >
                            <Checkbox>Film in parts</Checkbox>
                        </Form.Item>
                    </Col>
                </Row>
                {animeId && (
                    <SeasonFolderSuggestions
                        open={open}
                        tracker={tracker}
                        animeId={animeId}
                        library={library}
                        onLoaded={onSuggestionsLoaded}
                        folder={folder}
                        offset={isFilm ? 0 : offset}
                        // Both fields at once, as one input change; a "required" error shown before is cleared
                        onPick={(pickedFolder, pickedOffset) => form.setFields([
                            { name: "folder", value: pickedFolder, errors: [] },
                            { name: "episode_offset", value: pickedOffset, errors: [] },
                        ])}
                    />
                )}
                {!isFilm && <PlexmatchSection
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
                />}
            </Form>
            <Divider titlePlacement="start" style={{ marginTop: 0 }}>Preview</Divider>
            <ReorganizationPreview
                preview={preview}
                applyError={applyError}
                onDismissApplyError={clearApplyError}
                unownedFiles={unownedFiles}
                onUnownedFilesChange={setUnownedFiles}
                incompleteText={isFilm
                    ? (isEdit
                        ? "Choose the film folder to see what happens to the downloads of the anime."
                        : "Choose the anime and the film folder to see what happens to the downloads of the anime.")
                    : (isEdit
                        ? "Choose the folder and the offset to see what happens to the downloads of the anime."
                        : "Choose the anime, the folder and the offset to see what happens to the downloads of the anime.")}
            />
        </ReorganizationDrawer>
    );
}
