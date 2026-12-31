import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import ChoiceButtons from "@MangaBundle/components/shared/ChoiceButtons";
import CoverPicker from "@MangaBundle/components/shared/CoverPicker";
import EditDrawer from "@CoreBundle/components/detail/EditDrawer";
import LockableItem, { lockEdited, LocksItem } from "@MangaBundle/components/shared/LockableItem";
import TranslationGroupInput from "@MangaBundle/components/series/TranslationGroupInput";
import { editedFields, isChanged, mergeFields, mergeLocks, readable } from "@MangaBundle/utils/metadata";
import { PLAIN_NUMBERS, plainNumberLabel } from "@MangaBundle/utils/plainNumbers";
import { AS_LIBRARY, DIRECTIONS, MODES, nameOf } from "@MangaBundle/utils/readingModes";
import { Form, Input, InputNumber, Select } from "antd";
import React from "react";

/** The fields by the request that saves them */
const SETTINGS = ['title', 'original_url', 'translation_group', 'reading_mode', 'reading_direction', 'plain_number'];
const METADATA = ['description', 'authors', 'artists', 'genres', 'status', 'year'];
/** The fields with a lock; the cover has its own, see CoverPicker */
const LOCKABLE = ['title', ...METADATA];
/** The states of MangaBaka */
const STATUSES = ['releasing', 'completed', 'hiatus', 'cancelled', 'upcoming', 'unknown'].map(value => ({ value, label: readable(value) }));
/** A value of the buttons, which cannot be null */
const NUMBER_AS_LIBRARY = '';

const EMPTY = { description: null, authors: [], artists: [], genres: [], status: null, year: null, locked: [] };

const NamesInput = props => <Select mode="tags" open={false} suffixIcon={null} tokenSeparators={[',']} placeholder="Type a name and press Enter" {...props}/>;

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
    const { description, authors, artists, genres, status, year, locked } = series.metadata ?? EMPTY;
    const [savingCover, setSavingCover] = React.useState(false);

    // The page can be older than the server, which reads the metadata in the background
    const save = async (values, opened) => {
        let answer = await api.getSeries(series.id);
        if (editedFields(opened, values, SETTINGS).length > 0) {
            answer = await api.editSeries(series.id, mergeFields(opened, values, answer.data, SETTINGS));
            // The next request can fail: this one is done
            onSaved(answer.data);
        }

        const fresh = answer.data.metadata ?? EMPTY;
        const metadata = {
            ...mergeFields(opened, values, fresh, METADATA),
            locked: mergeLocks(opened, values, fresh.locked, LOCKABLE),
        };
        return isChanged(fresh, metadata) ? api.editSeriesMetadata(series.id, metadata) : answer;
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
            description,
            authors,
            artists,
            genres,
            status,
            year,
            locked: locked.filter(field => field !== 'cover'),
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
        <Form.Item
            label="Original URL"
            name="original_url"
            normalize={value => value.trim()}
            extra="The page the files were taken from. The series has a link to it."
            rules={[{ pattern: /^https?:\/\//i, message: 'Enter the whole address, with https://.' }]}
        >
            <Input maxLength={2000} inputMode="url" placeholder="https://"/>
        </Form.Item>
        <Form.Item label="Translation group" name="translation_group" extra="Choose one that another series has, or write a new one.">
            <TranslationGroupInput/>
        </Form.Item>
        <Form.Item label="Cover">
            <CoverPicker
                kind="series"
                id={series.id}
                title={series.title}
                coverUrl={series.cover_url}
                source={series.cover_source}
                locked={locked.includes('cover')}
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
        <LockableItem label="Description" name="description">
            <Input.TextArea autoSize={{ minRows: 4, maxRows: 14 }}/>
        </LockableItem>
        <LockableItem label="Authors" name="authors"><NamesInput/></LockableItem>
        <LockableItem label="Artists" name="artists"><NamesInput/></LockableItem>
        <LockableItem label="Genres" name="genres"><NamesInput/></LockableItem>
        <LockableItem label="Status" name="status">
            <Select allowClear options={STATUSES}/>
        </LockableItem>
        <LockableItem label="Year" name="year">
            <InputNumber min={1900} max={2100} precision={0} controls={false} style={{ width: '100%' }}/>
        </LockableItem>
    </EditDrawer>;
}
