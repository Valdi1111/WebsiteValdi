import { Typography } from "antd";
import React from "react";

// Names shown before "and 12 more"
const NAMES_SHOWN = 5;

export const LIST_STYLE = { margin: 0, paddingInlineStart: 20, wordBreak: 'break-word' };

/**
 * The first names of the items of an action, for the question asked before it: put it in a vertical Flex
 *
 * @template T
 * @param {Object} props
 * @param {T[]} props.items
 * @param {(item: T) => React.ReactNode} props.nameOf
 * @param {(item: T) => React.Key} [props.keyOf] its `id` by default
 */
export default function NameList({ items, nameOf, keyOf = item => item.id }) {
    return <>
        <ul style={LIST_STYLE}>
            {items.slice(0, NAMES_SHOWN).map(item => <li key={keyOf(item)}>{nameOf(item)}</li>)}
        </ul>
        {items.length > NAMES_SHOWN && <Typography.Text type="secondary">
            and {(items.length - NAMES_SHOWN).toLocaleString()} more
        </Typography.Text>}
    </>;
}
