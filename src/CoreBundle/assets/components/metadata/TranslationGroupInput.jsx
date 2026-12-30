import { AutoComplete } from "antd";
import React from "react";

/**
 * A free text that suggests the translation groups the series of every library already have. Without the suggestions it is
 * a field like the others.
 *
 * @param {Object} props the other ones are given by Form.Item
 * @param {() => Promise<{data: {translation_groups: string[]}}>} props.load stable
 */
export default function TranslationGroupInput({ load, ...props }) {
    const [groups, setGroups] = React.useState([]);

    React.useEffect(() => {
        let active = true;
        load().then(
            ({ data }) => active && setGroups(data.translation_groups),
            err => console.error("Could not load the translation groups:", err),
        );
        return () => {
            active = false;
        };
    }, [load]);

    return <AutoComplete
        allowClear
        maxLength={255}
        options={groups.map(value => ({ value }))}
        // One of them is already written: all of them show, to choose another one
        showSearch={{ filterOption: (text, { value }) => groups.includes(text) || value.toLowerCase().includes(text.trim().toLowerCase()) }}
        {...props}
    />;
}
