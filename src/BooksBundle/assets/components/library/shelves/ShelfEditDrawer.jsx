import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import CoverPicker from "@BooksBundle/components/library/series/CoverPicker";
import RanobeDbInput from "@BooksBundle/components/library/shelves/RanobeDbInput";
import { chosenSeries } from "@BooksBundle/utils/shelf";
import { useRefreshActivities } from "@CoreBundle/components/activity/ActivityProvider";
import EditDrawer from "@CoreBundle/components/detail/EditDrawer";
import LockableItem, { lockEdited, LocksItem } from "@CoreBundle/components/metadata/LockableItem";
import { changedMetadata, editedFields, LOCKABLE, mergeFields, metadataValues } from "@CoreBundle/components/metadata/metadata";
import MetadataFields from "@CoreBundle/components/metadata/MetadataFields";
import SourceFields from "@CoreBundle/components/metadata/SourceFields";
import { Form, Input } from "antd";
import React from "react";

/** The fields that are not in the metadata */
const SETTINGS = ['title', 'ranobedb_id', 'ranobedb_manual', 'original_url', 'translation_group'];

/** The lock of the name is called `title`, as the one of a series of the manga, and so is the field */
const settingsOf = ({ name, ranobedb_id, ranobedb_manual, original_url, translation_group }) => ({
    title: name, ranobedb_id, ranobedb_manual, original_url, translation_group,
});

/** The requests of the form of a shelf; valuesOf() gives the fields of what they answer */
const shelfRequests = (api, { id }) => ({
    valuesOf: shelf => shelf,
    read: () => api.getOne(id),
    edit: ({ title: name, ...settings }) => api.edit(id, { name, ...settings }),
    editMetadata: metadata => api.editMetadata(id, metadata),
});

/** The ones of a section of its page, which has no name of its own */
const sectionRequests = (api, { id }, section) => ({
    valuesOf: ({ part: { ranobedb, ...part } }) => ({ ...part, ranobedb_id: ranobedb?.id ?? null, ranobedb_manual: ranobedb?.manual ?? false }),
    // One that has no book any more is refused by the next request
    read: async () => {
        const { data } = await api.getBooks(id);
        return { data: data.groups.find(({ folder }) => folder === section.folder) ?? section };
    },
    edit: ({ original_url, translation_group, ...series }, edited) => api.editPart(id, {
        folder: section.name, ranobedb_id: chosenSeries(series, edited), original_url, translation_group,
    }),
    editMetadata: metadata => api.editPartMetadata(id, { folder: section.name, ...metadata }),
});

/**
 * "Edit shelf": the name, its series on RanobeDB, where its files come from, the cover, and the metadata with their locks.
 * The same for a section of its page, which has no name and no cover.
 *
 * @param {Object} props the other ones are of EditDrawer
 * @param {Object} props.shelf as GET /shelves/{shelf} answers it
 * @param {?import("./BookGroupSections").BookGroup} [props.section] a sub-folder, to edit it instead of the shelf
 * @param {boolean} props.open
 * @param {() => void} props.onClose
 * @param {(saved: Object) => void} props.onSaved gets the shelf or the section, at the end and while the drawer is still open
 */
export default function ShelfEditDrawer({ shelf, section = null, onSaved, ...props }) {
    const api = useBackendApi().shelves();
    const refreshActivities = useRefreshActivities();
    const [savingCover, setSavingCover] = React.useState(false);
    const requests = section ? sectionRequests(api, shelf, section) : shelfRequests(api, shelf);
    const initial = requests.valuesOf(section ?? shelf);

    // The page can be older than the server, which reads the metadata in the background
    const save = async (values, opened) => {
        let answer = await requests.read();
        const edited = editedFields(opened, values, SETTINGS);
        if (edited.length > 0) {
            answer = await requests.edit(mergeFields(opened, values, settingsOf(requests.valuesOf(answer.data)), SETTINGS), edited);
            // The next request can fail: this one is done
            onSaved(answer.data);
            if (!section && (edited.includes('ranobedb_id') || edited.includes('ranobedb_manual'))) {
                // The worker looks for the match again
                refreshActivities();
            }
        }

        const metadata = changedMetadata(opened, values, requests.valuesOf(answer.data).metadata);
        return metadata ? requests.editMetadata(metadata) : answer;
    };

    return <EditDrawer
        title={section ? `Edit “${section.name}”` : 'Edit shelf'}
        path={section ? section.folder : shelf.path}
        initialValues={{ ...settingsOf(initial), ...metadataValues(initial.metadata) }}
        onEdit={lockEdited(LOCKABLE)}
        busy={savingCover}
        save={save}
        onSaved={onSaved}
        {...props}
    >
        <LocksItem/>
        {!section && <LockableItem label="Name" name="title" rules={[{ required: true, whitespace: true, message: 'Enter the shelf name.' }]}>
            <Input maxLength={255}/>
        </LockableItem>}
        <Form.Item
            label="RanobeDB series"
            name="ranobedb_id"
            extra={<>The number in the address of the series on <a href="https://ranobedb.org/series" target="_blank" rel="noreferrer">ranobedb.org</a>, {section ? 'for its volumes. Empty: found by the titles of the books.' : 'for the name and the new volumes. Empty: found by the shelf name.'}</>}
        >
            <RanobeDbInput title={section ? section.part.ranobedb?.title ?? section.name : shelf.name}/>
        </Form.Item>
        <SourceFields loadGroups={api.getTranslationGroups}/>
        {!section && <Form.Item label="Cover">
            <CoverPicker
                title={shelf.name}
                coverUrl={shelf.cover_url}
                source={shelf.cover_source}
                automaticLabel="The cover of the first volume"
                locked={shelf.metadata?.locked.includes('cover') ?? false}
                load={() => api.getCovers(shelf.id)}
                choose={cover => api.chooseCover(shelf.id, cover)}
                upload={file => api.uploadCover(shelf.id, file)}
                reset={() => api.resetCover(shelf.id)}
                onChanged={onSaved}
                saving={savingCover}
                onSaving={setSavingCover}
            />
        </Form.Item>}
        <MetadataFields artistsLabel="Illustrators"/>
    </EditDrawer>;
}
