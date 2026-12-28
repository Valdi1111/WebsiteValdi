import EditDrawer from "@MangaBundle/components/shared/EditDrawer";
import { Form, Radio } from "antd";
import React from "react";

/**
 * One choice for all the selected items
 *
 * @param {Object} props the other ones are of EditDrawer
 * @param {string} props.label
 * @param {{value: string, label: string}[]} props.options
 * @param {(choice: string) => Promise<{data: Object}>} props.save
 */
export default function ChoiceDrawer({ label, options, save, ...props }) {
    return <EditDrawer initialValues={{}} save={({ choice }) => save(choice)} {...props}>
        <Form.Item label={label} name="choice" rules={[{ required: true, message: 'Choose one.' }]}>
            <Radio.Group vertical options={options}/>
        </Form.Item>
    </EditDrawer>;
}
