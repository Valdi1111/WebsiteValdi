import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import CoverPicker from "@BooksBundle/components/library/series/CoverPicker";
import RanobeDbInput from "@BooksBundle/components/library/shelves/RanobeDbInput";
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

/**
 * "Edit shelf": the name, its series on RanobeDB, where its files come from, the cover, and the metadata with their locks.
 *
 * @param {Object} props the other ones are of EditDrawer
 * @param {Object} props.shelf as GET /shelves/{shelf} answers it
 * @param {boolean} props.open
 * @param {() => void} props.onClose
 * @param {(shelf: Object) => void} props.onSaved at the end, and while the drawer is still open
 */
export default function ShelfEditDrawer({ shelf, onSaved, ...props }) {
    const api = useBackendApi().shelves();
    const refreshActivities = useRefreshActivities();
    const [savingCover, setSavingCover] = React.useState(false);

    // The page can be older than the server, which reads the metadata in the background
    const save = async (values, opened) => {
        let answer = await api.getOne(shelf.id);
        const edited = editedFields(opened, values, SETTINGS);
        if (edited.length > 0) {
            const { title: name, ...settings } = mergeFields(opened, values, settingsOf(answer.data), SETTINGS);
            answer = await api.edit(shelf.id, { name, ...settings });
            // The next request can fail: this one is done
            onSaved(answer.data);
            if (edited.includes('ranobedb_id') || edited.includes('ranobedb_manual')) {
                // The worker looks for the match again
                refreshActivities();
            }
        }

        const metadata = changedMetadata(opened, values, answer.data.metadata);
        return metadata ? api.editMetadata(shelf.id, metadata) : answer;
    };

    return <EditDrawer
        title="Edit shelf"
        path={shelf.path}
        initialValues={{ ...settingsOf(shelf), ...metadataValues(shelf.metadata) }}
        onEdit={lockEdited(LOCKABLE)}
        busy={savingCover}
        save={save}
        onSaved={onSaved}
        {...props}
    >
        <LocksItem/>
        <LockableItem label="Name" name="title" rules={[{ required: true, whitespace: true, message: 'Enter the shelf name.' }]}>
            <Input maxLength={255}/>
        </LockableItem>
        <Form.Item
            label="RanobeDB series"
            name="ranobedb_id"
            extra={<>The number in the address of the series on <a href="https://ranobedb.org/series" target="_blank" rel="noreferrer">ranobedb.org</a>, for the name and the new volumes. Empty: found by the shelf name.</>}
        >
            <RanobeDbInput title={shelf.name}/>
        </Form.Item>
        <SourceFields loadGroups={api.getTranslationGroups}/>
        <Form.Item label="Cover">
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
        </Form.Item>
        <MetadataFields artistsLabel="Illustrators"/>
    </EditDrawer>;
}
