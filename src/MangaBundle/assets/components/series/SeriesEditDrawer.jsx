import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import EditDrawer from "@MangaBundle/components/series/EditDrawer";
import { READING_MODE_LABELS } from "@MangaBundle/utils/readingModes";
import { Form, Input, Radio } from "antd";
import React from "react";

/**
 * "Edit series": the title and the reading mode.
 *
 * @param {Object} props
 * @param {Object} props.series
 * @param {boolean} props.open
 * @param {() => void} props.onClose
 * @param {(series: Object) => void} props.onSaved SeriesDetail
 */
export default function SeriesEditDrawer({ series, ...props }) {
    const api = useBackendApi();

    return <EditDrawer
        title="Edit series"
        path={series.path}
        initialValues={{ title: series.title, reading_mode: series.reading_mode }}
        save={values => api.editSeries(series.id, values)}
        {...props}
    >
        <Form.Item label="Title" name="title" rules={[{ required: true, whitespace: true, message: 'Enter the title.' }]}>
            <Input maxLength={255}/>
        </Form.Item>
        <Form.Item
            label="Reading mode"
            name="reading_mode"
            extra="Automatic: vertical when the pages are much taller than wide, else right to left. Everyone can choose another one in the reader."
        >
            <Radio.Group vertical options={Object.entries(READING_MODE_LABELS).map(([value, label]) => ({ value, label }))}/>
        </Form.Item>
    </EditDrawer>;
}
