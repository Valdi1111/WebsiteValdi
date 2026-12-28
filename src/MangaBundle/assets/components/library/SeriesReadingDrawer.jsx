import ChoiceButtons from "@MangaBundle/components/shared/ChoiceButtons";
import EditDrawer from "@MangaBundle/components/shared/EditDrawer";
import { AS_LIBRARY, DIRECTIONS, MODES } from "@MangaBundle/utils/readingModes";
import { Form } from "antd";
import React from "react";

const AS_IT_IS = { value: '', label: 'As it is' };

/**
 * The reading mode and the direction of several series: each one changes only when it is chosen
 *
 * @param {Object} props the other ones are of EditDrawer
 * @param {(data: {reading_mode: ?string, reading_direction: ?string}) => Promise<{data: Object}>} props.save
 */
export default function SeriesReadingDrawer({ save, ...props }) {
    return <EditDrawer
        initialValues={{ reading_mode: AS_IT_IS.value, reading_direction: AS_IT_IS.value }}
        save={({ reading_mode: mode, reading_direction: direction }) => save({ reading_mode: mode || null, reading_direction: direction || null })}
        {...props}
    >
        <Form.Item label="Reading mode" name="reading_mode">
            <ChoiceButtons options={[AS_IT_IS, AS_LIBRARY, ...MODES]}/>
        </Form.Item>
        <Form.Item label="Direction" name="reading_direction">
            <ChoiceButtons options={[AS_IT_IS, AS_LIBRARY, ...DIRECTIONS]}/>
        </Form.Item>
    </EditDrawer>;
}
