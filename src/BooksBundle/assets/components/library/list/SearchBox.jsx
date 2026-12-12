import { SearchOutlined } from "@ant-design/icons";
import { Input } from "antd";
import React from "react";

/**
 * A search box over a value kept in the URL. It keeps its own text while typing and sends it `delay` ms after the
 * last key (or at Enter), so the URL, which react-router updates in a transition, never rewrites what is being typed.
 * The text follows the URL only when the URL changes by itself (the back button, a cleared filter tag).
 *
 * @param {string} value the search in the URL
 * @param {(value: string) => void} onSearch
 * @param {string} placeholder
 * @param {number} [delay]
 * @param {Object} [style]
 */
export default function SearchBox({ value, onSearch, placeholder, delay = 300, style }) {
    const [text, setText] = React.useState(value);
    // The last text sent: the URL coming back with it is not a change from outside
    const sent = React.useRef(value);

    React.useEffect(() => {
        if (value !== sent.current) {
            sent.current = value;
            setText(value);
        }
    }, [value]);

    const send = React.useCallback(next => {
        const trimmed = next.trim();
        if (trimmed !== sent.current) {
            sent.current = trimmed;
            onSearch(trimmed);
        }
    }, [onSearch]);

    React.useEffect(() => {
        const timer = setTimeout(() => send(text), delay);
        return () => clearTimeout(timer);
    }, [text, delay, send]);

    return <Input
        allowClear
        prefix={<SearchOutlined/>}
        placeholder={placeholder}
        value={text}
        onChange={e => setText(e.target.value)}
        onPressEnter={() => send(text)}
        style={{ flex: '1 1 220px', maxWidth: 420, ...style }}
        aria-label={placeholder}
    />;
}
