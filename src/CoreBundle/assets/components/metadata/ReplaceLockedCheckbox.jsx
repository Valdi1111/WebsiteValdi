import { Checkbox, Typography } from "antd";
import React from "react";

/**
 * In the question of a refresh of the metadata
 *
 * @param {Object} props
 * @param {(checked: boolean) => void} props.onChange
 */
export default function ReplaceLockedCheckbox({ onChange }) {
    return <Checkbox onChange={event => onChange(event.target.checked)}>
        Replace the locked fields too
        <Typography.Text type="secondary" style={{ display: 'block', fontSize: 12 }}>What was corrected by hand is lost.</Typography.Text>
    </Checkbox>;
}
