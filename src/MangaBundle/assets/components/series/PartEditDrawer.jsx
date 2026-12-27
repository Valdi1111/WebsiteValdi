import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import EditDrawer from "@MangaBundle/components/series/EditDrawer";
import { Form, InputNumber, Radio } from "antd";
import React from "react";

/**
 * "Edit volume" or "Edit chapter": what it is, its number and its place among the others.
 *
 * @param {Object} props
 * @param {Object} props.part
 * @param {number} props.count parts of the series
 * @param {boolean} props.open
 * @param {() => void} props.onClose
 * @param {(series: Object) => void} props.onSaved SeriesDetail
 */
export default function PartEditDrawer({ part, count, ...props }) {
    const api = useBackendApi();

    return <EditDrawer
        title={`Edit ${part.kind}`}
        path={part.path || part.name}
        initialValues={{ kind: part.kind, number: part.number, fixed_position: part.fixed_position }}
        save={({ kind, number, fixed_position: place }) => api.editPart(part.id, { kind, number: number ?? null, fixed_position: place ?? null })}
        {...props}
    >
        <Form.Item label="Kind" name="kind">
            <Radio.Group options={[{ value: 'volume', label: 'Volume' }, { value: 'chapter', label: 'Chapter' }]}/>
        </Form.Item>
        <Form.Item label="Number" name="number" extra="Empty: the name of the file is shown.">
            <InputNumber min={0} controls={false} inputMode="decimal" style={{ width: '100%' }}/>
        </Form.Item>
        <Form.Item
            label="Place in the list"
            name="fixed_position"
            extra={`From 1 to ${count}. Empty: automatic, the volumes and then the chapters by their number.`}
        >
            <InputNumber min={1} max={count} precision={0} controls={false} placeholder={`Automatic (${part.position})`} style={{ width: '100%' }}/>
        </Form.Item>
    </EditDrawer>;
}
