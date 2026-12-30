import CoverPicker from "@BooksBundle/components/library/series/CoverPicker";
import EditDrawer from "@CoreBundle/components/detail/EditDrawer";
import LockableItem, { lockEdited, LocksItem } from "@CoreBundle/components/metadata/LockableItem";
import { changedMetadata, editedFields, LOCKABLE, mergeFields, metadataValues } from "@CoreBundle/components/metadata/metadata";
import MetadataFields from "@CoreBundle/components/metadata/MetadataFields";
import SourceFields from "@CoreBundle/components/metadata/SourceFields";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import ChoiceButtons from "@MangaBundle/components/shared/ChoiceButtons";
import { PLAIN_NUMBERS, plainNumberLabel } from "@MangaBundle/utils/plainNumbers";
import { AS_LIBRARY, DIRECTIONS, MODES, nameOf } from "@MangaBundle/utils/readingModes";
import { Form, Input } from "antd";
import React from "react";

/** The fields that are not in the metadata */
const SETTINGS = ['title', 'original_url', 'translation_group', 'reading_mode', 'reading_direction', 'plain_number'];
/** A value of the buttons, which cannot be null */
const NUMBER_AS_LIBRARY = '';

/**
 * "Edit series": the title, how it is read, the cover, and the metadata with their locks.
 *
 * @param {Object} props the other ones are of EditDrawer
 * @param {Object} props.series SeriesDetail
 * @param {boolean} props.open
 * @param {() => void} props.onClose
 * @param {(series: Object) => void} props.onSaved SeriesDetail: at the end, and while the drawer is still open
 */
export default function SeriesEditDrawer({ series, onSaved, ...props }) {
    const api = useBackendApi();
    const [savingCover, setSavingCover] = React.useState(false);

    // The page can be older than the server, which reads the metadata in the background
    const save = async (values, opened) => {
        let answer = await api.getSeries(series.id);
        if (editedFields(opened, values, SETTINGS).length > 0) {
            answer = await api.editSeries(series.id, mergeFields(opened, values, answer.data, SETTINGS));
            // The next request can fail: this one is done
            onSaved(answer.data);
        }

        const metadata = changedMetadata(opened, values, answer.data.metadata);
        return metadata ? api.editSeriesMetadata(series.id, metadata) : answer;
    };

    return <EditDrawer
        title="Edit series"
        path={series.path}
        initialValues={{
            title: series.title,
            original_url: series.original_url,
            translation_group: series.translation_group,
            reading_mode: series.reading_mode,
            reading_direction: series.reading_direction,
            plain_number: series.plain_number ?? NUMBER_AS_LIBRARY,
            ...metadataValues(series.metadata),
        }}
        onEdit={lockEdited(LOCKABLE)}
        busy={savingCover}
        save={save}
        onSaved={onSaved}
        {...props}
    >
        <LocksItem/>
        <LockableItem label="Title" name="title" rules={[{ required: true, whitespace: true, message: 'Enter the title.' }]}>
            <Input maxLength={255}/>
        </LockableItem>
        <SourceFields loadGroups={api.getTranslationGroups}/>
        <Form.Item label="Cover">
            <CoverPicker
                title={series.title}
                coverUrl={series.cover_url}
                source={series.cover_source}
                automaticLabel="The first page"
                locked={series.metadata?.locked.includes('cover') ?? false}
                load={() => api.getCovers('series', series.id)}
                choose={cover => api.chooseCover('series', series.id, cover)}
                upload={file => api.uploadCover('series', series.id, file)}
                reset={() => api.resetCover('series', series.id)}
                onChanged={onSaved}
                saving={savingCover}
                onSaving={setSavingCover}
            />
        </Form.Item>
        <Form.Item
            label="Reading mode"
            name="reading_mode"
            extra={`The library: ${nameOf(MODES, series.library_reading_mode)}. Everyone can choose another one in the reader.`}
        >
            <ChoiceButtons options={[AS_LIBRARY, ...MODES]}/>
        </Form.Item>
        <Form.Item
            label="Direction"
            name="reading_direction"
            extra={`The library: ${nameOf(DIRECTIONS, series.library_reading_direction)}. Everyone can choose another one in the reader.`}
        >
            <ChoiceButtons options={[AS_LIBRARY, ...DIRECTIONS]}/>
        </Form.Item>
        <Form.Item
            label="Files named with a number only"
            name="plain_number"
            extra={`The library: ${plainNumberLabel(series.library_plain_number).toLowerCase()}. Such as 012.cbz. What was corrected by hand stays.`}
        >
            <ChoiceButtons options={[{ value: NUMBER_AS_LIBRARY, label: 'As the library' }, ...PLAIN_NUMBERS]}/>
        </Form.Item>
        <MetadataFields/>
    </EditDrawer>;
}
