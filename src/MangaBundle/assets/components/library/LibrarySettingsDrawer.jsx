import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import EditDrawer from "@MangaBundle/components/shared/EditDrawer";
import { PLAIN_NUMBERS } from "@MangaBundle/utils/plainNumbers";
import { READING_MODE_LABELS } from "@MangaBundle/utils/readingModes";
import { Form, Radio } from "antd";
import React from "react";

/**
 * "Settings" of the library, which each series can change for itself
 *
 * @param {Object} props the ones of EditDrawer
 * @param {boolean} props.open
 * @param {() => void} props.onClose
 * @param {() => void} props.onSaved
 */
export default function LibrarySettingsDrawer(props) {
    const api = useBackendApi();

    return <EditDrawer
        title="Settings of the library"
        load={() => api.getSettings().then(({ data }) => data)}
        save={values => api.editSettings(values)}
        {...props}
    >
        <Form.Item
            label="Reading mode"
            name="reading_mode"
            extra="For the series without one of their own. Automatic: vertical when the pages are much taller than wide, else left to right for a manhwa matched with MangaBaka and right to left for the others."
        >
            <Radio.Group vertical options={Object.entries(READING_MODE_LABELS).map(([value, label]) => ({ value, label }))}/>
        </Form.Item>
        <Form.Item
            label="Files named with a number only"
            name="plain_number"
            extra="Such as 012.cbz. Automatic: a volume when it is a .cbz, else a chapter. The volumes and chapters already there change too, except the ones corrected by hand."
        >
            <Radio.Group vertical options={PLAIN_NUMBERS}/>
        </Form.Item>
    </EditDrawer>;
}
