import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import ChoiceButtons from "@MangaBundle/components/shared/ChoiceButtons";
import EditDrawer from "@MangaBundle/components/shared/EditDrawer";
import { LIBRARY_CONTENTS } from "@MangaBundle/utils/libraryContents";
import { PLAIN_NUMBERS } from "@MangaBundle/utils/plainNumbers";
import { AS_AUTOMATIC, DIRECTIONS, MODES } from "@MangaBundle/utils/readingModes";
import { Form } from "antd";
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
            label="Contents"
            name="content"
            extra="The automatic match with MangaBaka takes only series of this type. After a change it looks again for the ones without a match."
        >
            <ChoiceButtons options={LIBRARY_CONTENTS}/>
        </Form.Item>
        <Form.Item
            label="Reading mode"
            name="reading_mode"
            extra="For the series without one of their own. Automatic: a long strip when the pages are much taller than wide."
        >
            <ChoiceButtons options={[AS_AUTOMATIC, ...MODES]}/>
        </Form.Item>
        <Form.Item
            label="Direction"
            name="reading_direction"
            extra="For the series without one of their own. Automatic: left to right for a manhwa, and right to left for the others."
        >
            <ChoiceButtons options={[AS_AUTOMATIC, ...DIRECTIONS]}/>
        </Form.Item>
        <Form.Item
            label="Files named with a number only"
            name="plain_number"
            extra="Such as 012.cbz. Automatic: a volume when it is a .cbz, else a chapter. The volumes and chapters already there change too, except the ones corrected by hand."
        >
            <ChoiceButtons options={PLAIN_NUMBERS}/>
        </Form.Item>
    </EditDrawer>;
}
