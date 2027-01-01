import { errorDetail } from "@CoreBundle/api-utils";
import ReplaceLockedCheckbox from "@CoreBundle/components/metadata/ReplaceLockedCheckbox";
import NameList from "@CoreBundle/components/selection/NameList";
import { formatCount } from "@CoreBundle/format-utils";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import RemovalSummary from "@MangaBundle/components/shared/RemovalSummary";
import { isMissing, nounOf } from "@MangaBundle/utils/parts";
import { App, Flex } from "antd";
import React from "react";

/** What a refresh reads, by the kind of the items */
const REFRESH_NOTES = {
    library: 'Every series of the library is read again from MangaBaka, with its volumes. It goes on in the background.',
    series: 'The data are read again from MangaBaka, also the ones of the volumes. It goes on in the background.',
    parts: 'A volume is read again from MangaBaka and from its file, a chapter from its file only.',
};

/** @param {Object} item a Series, or a Part of withFullNames() */
const nameOf = item => item.title ?? item.full_name;

/**
 * “Solo Leveling”, "2 series", "3 chapters"
 *
 * @param {'series'|'parts'} kind
 * @param {Object[]} items Series[] or Part[]
 * @returns {string}
 */
export function nameItems(kind, items) {
    if (items.length === 1) {
        return `“${nameOf(items[0])}”`;
    }
    return kind === 'series' ? `${items.length.toLocaleString()} series` : formatCount(items.length, nounOf(items));
}

const idsOf = items => items.map(item => item.id);

/** What a question says under its title, which has the name of one item and only the number of several */
const withNames = (items, text) => <Flex vertical gap={12}>
    {items.length > 1 && <NameList items={items} nameOf={nameOf}/>}
    {text}
</Flex>;

/**
 * What can be done to series and to parts, one or several, in the library and in the page of a series: `mark` is for every
 * user, the others for the admins. Each action asks first, but `count`, which is as easy to undo. `onDone` is called after
 * it succeeded.
 *
 * @returns {{
 *     mark: (kind: 'series'|'parts', items: Object[], read: boolean, onDone: () => void) => void,
 *     remove: (kind: 'series'|'parts', items: Object[], onDone: () => void, onFailed: () => void) => void,
 *     ignore: (kind: 'series'|'parts', items: Object[], onDone: () => void) => void,
 *     count: (parts: Object[], counted: boolean, onDone: () => void) => void,
 *     refresh: (kind: 'library'|'series'|'parts', items: Object[], start: (data: Object) => void) => void,
 *     convert: (parts: Object[], start: (ids: number[]) => void) => void,
 * }} stable functions. `refresh` gives `start` the body of refreshMetadata(). `onFailed`: some can be deleted all the same
 */
export default function useItemActions() {
    const api = useBackendApi();
    const { message, modal } = App.useApp();

    return React.useMemo(() => ({
        mark: (kind, items, read, onDone) => {
            const status = read ? 'read' : 'unread';
            const name = nameItems(kind, items);
            modal.confirm({
                title: `Mark ${name} as ${status}?`,
                content: withNames(items, kind === 'series'
                    ? 'Every volume and chapter is marked. Your place in them is cleared.'
                    : `Your place in ${items.length === 1 ? 'it' : 'them'} is cleared.`),
                okText: `Mark as ${status}`,
                onOk: () => {
                    const request = api.withLoadingMessage({
                        key: 'manga-mark',
                        loadingContent: `Marking as ${status}...`,
                        successContent: `${name} marked as ${status}`,
                    });
                    const [markRead, markUnread] = kind === 'series'
                        ? [request.markSeriesRead, request.markSeriesUnread]
                        : [request.markRead, request.markUnread];
                    return (read ? markRead : markUnread)(idsOf(items)).then(() => onDone());
                },
            });
        },
        remove: (kind, items, onDone, onFailed) => {
            const body = { [kind]: idsOf(items) };
            const name = nameItems(kind, items);
            api.withErrorHandling().getRemoval(body).then(({ data }) => {
                let files = false;
                modal.confirm({
                    title: `Delete ${name}?`,
                    width: 520,
                    content: withNames(items, <RemovalSummary
                        removal={data}
                        onDisk={!items.every(isMissing)}
                        onFilesChange={checked => {
                            files = checked;
                        }}
                    />),
                    okText: 'Delete',
                    okButtonProps: { danger: true },
                    focusable: { autoFocusButton: 'cancel' },
                    onOk: () => api.remove(body, files).then(() => {
                        message.success(`${name} deleted`);
                        onDone();
                    }, err => {
                        // Not a message that goes away: it can have the names of the files that stay
                        modal.error({ title: `${name} could not be deleted`, content: errorDetail(err) });
                        onFailed();
                    }),
                });
            }, () => {});
        },
        ignore: (kind, items, onDone) => {
            const name = nameItems(kind, items);
            modal.confirm({
                title: `Ignore ${name}?`,
                content: withNames(items, 'Hidden for every user, with a line in the .mangaignore on the disk. The files and the progress stay, and “Restore” in the list of what is ignored brings it back.'),
                okText: 'Ignore',
                onOk: () => api.withLoadingMessage({
                    key: 'manga-ignore',
                    loadingContent: 'Ignoring...',
                    successContent: `${name} ignored`,
                }).ignore({ [kind]: idsOf(items) }).then(() => onDone()),
            });
        },
        count: (parts, counted, onDone) => {
            const name = nameItems('parts', parts);
            api.withLoadingMessage({
                key: 'manga-count',
                loadingContent: 'Saving...',
                successContent: counted ? `${name} counted again` : `${name} left out of the count`,
            }).editSeveralParts(idsOf(parts), { counted }).then(() => onDone(), () => {});
        },
        refresh: (kind, items, start) => {
            let replaceLocked = false;
            modal.confirm({
                title: `Refresh the metadata of ${kind === 'library' ? 'the library' : nameItems(kind, items)}?`,
                content: withNames(items, <>
                    {REFRESH_NOTES[kind]}
                    <ReplaceLockedCheckbox onChange={checked => {
                        replaceLocked = checked;
                    }}/>
                </>),
                okText: 'Refresh',
                onOk: () => start({ ...(kind === 'library' ? {} : { [kind]: idsOf(items) }), replace_locked: replaceLocked }),
            });
        },
        convert: (parts, start) => {
            modal.confirm({
                title: `Convert ${nameItems('parts', parts)} to CBZ?`,
                content: withNames(parts, 'A .cbz with the same pages takes the place of each .cbr on the disk. The progress stays. It goes on in the background.'),
                okText: 'Convert',
                onOk: () => start(idsOf(parts)),
            });
        },
    }), [api, message, modal]);
}
