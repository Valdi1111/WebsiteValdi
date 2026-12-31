import CoverPicker from "@BooksBundle/components/library/series/CoverPicker";
import EditDrawer from "@CoreBundle/components/detail/EditDrawer";
import LockableItem, { lockEdited, LocksItem } from "@CoreBundle/components/metadata/LockableItem";
import { mergeFields, mergeLocks, touchedFields } from "@CoreBundle/components/metadata/metadata";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import ChoiceButtons from "@MangaBundle/components/shared/ChoiceButtons";
import { DatePicker, Form, Input, InputNumber } from "antd";
import dayjs from "dayjs";
import React from "react";

/** The fields by the request that saves them */
const PLACE = ['kind', 'number', 'fixed_position'];
const TEXTS = ['description', 'release_date'];
/** The fields with a lock; the cover has its own, see CoverPicker */
const LOCKABLE = ['kind', 'number', ...TEXTS];

/**
 * "Edit volume" or "Edit chapter": what it is, its number, its place among the others and its cover. A volume also has a
 * description and a release date, which are asked for when the drawer opens.
 *
 * @param {Object} props the other ones are of EditDrawer
 * @param {Object} props.part
 * @param {number} props.count parts of the series
 * @param {boolean} props.open
 * @param {() => void} props.onClose
 * @param {(series: Object) => void} props.onSaved SeriesDetail: at the end, and while the drawer is still open
 */
export default function PartEditDrawer({ part, count, onSaved, ...props }) {
    const api = useBackendApi();
    const isVolume = part.kind === 'volume';
    const [savingCover, setSavingCover] = React.useState(false);
    const load = () => api.getPartMetadata(part.id).then(({ data }) => ({ description: data.description, release_date: data.release_date }));

    // The page can be older than the server, which reads the files and the metadata in the background
    const save = async (values, opened) => {
        if (isVolume && touchedFields(opened, values, TEXTS).length > 0) {
            const { data: fresh } = await api.getPartMetadata(part.id);
            await api.editPartMetadata(part.id, {
                ...mergeFields(opened, values, fresh, TEXTS),
                locked: mergeLocks(opened, values, fresh.locked, TEXTS),
            });
        }

        const answer = await api.getSeries(part.series_id);
        if (touchedFields(opened, values, PLACE).length === 0) {
            return answer;
        }
        // The next request can fail: the texts are saved
        onSaved(answer.data);
        // One that is gone meanwhile: the server says so
        const fresh = answer.data.parts.find(({ id }) => id === part.id) ?? part;
        return api.editPart(part.id, {
            ...mergeFields(opened, values, fresh, PLACE),
            locked: mergeLocks(opened, values, fresh.locked, PLACE).filter(field => PLACE.includes(field)),
        });
    };

    return <EditDrawer
        title={`Edit ${part.kind}`}
        path={part.path || part.name}
        initialValues={{
            kind: part.kind,
            number: part.number,
            fixed_position: part.fixed_position,
            locked: part.locked.filter(field => LOCKABLE.includes(field)),
        }}
        load={isVolume ? load : undefined}
        onEdit={lockEdited(LOCKABLE)}
        busy={savingCover}
        save={save}
        onSaved={onSaved}
        {...props}
    >
        <LocksItem/>
        <LockableItem label="Kind" name="kind">
            <ChoiceButtons options={[{ value: 'volume', label: 'Volume' }, { value: 'chapter', label: 'Chapter' }]}/>
        </LockableItem>
        <LockableItem label="Number" name="number" extra="Empty: the name of the file is shown.">
            <InputNumber min={0} controls={false} inputMode="decimal" style={{ width: '100%' }}/>
        </LockableItem>
        <Form.Item
            label="Place in the list"
            name="fixed_position"
            extra={`From 1 to ${count}. Empty: automatic, the volumes and then the chapters by their number.`}
        >
            <InputNumber min={1} max={count} precision={0} controls={false} placeholder={`Automatic (${part.position})`} style={{ width: '100%' }}/>
        </Form.Item>
        <Form.Item label="Cover">
            <CoverPicker
                title={part.label}
                coverUrl={part.cover_url}
                source={part.cover_source}
                automaticLabel="The first page"
                locked={part.locked.includes('cover')}
                load={() => api.getCovers('parts', part.id)}
                choose={cover => api.chooseCover('parts', part.id, cover)}
                upload={file => api.uploadCover('parts', part.id, file)}
                reset={() => api.resetCover('parts', part.id)}
                onChanged={onSaved}
                saving={savingCover}
                onSaving={setSavingCover}
            />
        </Form.Item>
        {isVolume && <>
            <LockableItem label="Description" name="description">
                <Input.TextArea autoSize={{ minRows: 4, maxRows: 14 }}/>
            </LockableItem>
            <LockableItem
                label="Release date"
                name="release_date"
                getValueProps={date => ({ value: date ? dayjs(date) : null })}
                normalize={date => date?.format('YYYY-MM-DD') ?? null}
            >
                <DatePicker
                    format="D MMM YYYY"
                    style={{ width: '100%' }}
                    // It takes the date that was typed, and would also send the form
                    onKeyDown={event => event.key === 'Enter' && event.preventDefault()}
                />
            </LockableItem>
        </>}
    </EditDrawer>;
}
