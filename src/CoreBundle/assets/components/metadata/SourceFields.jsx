import TranslationGroupInput from "@CoreBundle/components/metadata/TranslationGroupInput";
import { Form, Input } from "antd";
import React from "react";

/**
 * Where the files of a series come from, and who translated it, in an EditDrawer
 *
 * @param {Object} props
 * @param {() => Promise<{data: {translation_groups: string[]}}>} props.loadGroups stable
 */
export default function SourceFields({ loadGroups }) {
    return <>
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
            <TranslationGroupInput load={loadGroups}/>
        </Form.Item>
    </>;
}
