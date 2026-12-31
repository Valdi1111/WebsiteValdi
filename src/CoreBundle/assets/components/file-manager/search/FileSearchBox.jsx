import { cleanText } from "@CoreBundle/components/file-manager/address";
import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import { isSearchable, MIN_SEARCH_LENGTH } from "@CoreBundle/components/file-manager/search/searchText";
import { SearchOutlined } from "@ant-design/icons";
import { Input, Tooltip } from "antd";
import React from "react";

// From the last key to the search
const DELAY_MS = 400;

/**
 * The search field of the file manager. The search is in the address of the page: the field keeps its own text while
 * typing and sends it a moment after the last key, or at once with Enter, which also repeats a search that has ended.
 * Escape and the cross close the search, or only take the text out of one that also has tags. The text follows the address
 * when that changes by itself (the back button).
 *
 * @param {boolean} [autoFocus]
 * @param {() => void} [onEmpty] when the text was deleted: the search is closed, the field is still being used
 * @param {() => void} [onEscape]
 * @param {Object} [style]
 */
export default function FileSearchBox({ autoFocus = false, onEmpty, onEscape, style }) {
    const { query, search, searchResults } = useFileManager();
    const [text, setText] = React.useState(query ?? '');
    const [focused, setFocused] = React.useState(false);
    // The last text sent: the address coming back with it is not a change from outside
    const sent = React.useRef(query ?? '');

    React.useEffect(() => {
        const current = query ?? '';
        if (current !== sent.current) {
            sent.current = current;
            setText(current);
        }
    }, [query]);

    const send = React.useCallback(typed => {
        const next = cleanText(typed);
        if (next !== sent.current && isSearchable(next)) {
            sent.current = next;
            search({ query: next });
        }
    }, [search]);

    React.useEffect(() => {
        const timer = setTimeout(() => send(text), DELAY_MS);
        return () => clearTimeout(timer);
    }, [text, send]);

    const close = () => {
        sent.current = '';
        setText('');
        search({ query: null });
    };

    const tooShort = cleanText(text) !== '' && !isSearchable(text);

    return <Tooltip open={focused && tooShort} title={`Type at least ${MIN_SEARCH_LENGTH} characters`} placement="bottom">
        <Input
            value={text}
            placeholder="Search files"
            aria-label="Search files"
            prefix={<SearchOutlined/>}
            allowClear
            autoFocus={autoFocus}
            onFocus={() => setFocused(true)}
            onBlur={() => setFocused(false)}
            onChange={event => {
                if (event.target.value === '') {
                    onEmpty?.();
                    close();
                } else {
                    setText(event.target.value);
                }
            }}
            onPressEnter={() => {
                if (cleanText(text) !== query) {
                    send(text);
                } else if (searchResults.status !== 'loading') {
                    searchResults.retry();
                }
            }}
            onKeyDown={event => {
                // Not while an input method is choosing a character
                if (event.key === 'Escape' && !event.nativeEvent.isComposing) {
                    close();
                    event.target.blur();
                    onEscape?.();
                }
            }}
            style={{ width: focused || query !== null ? 340 : 200, transition: 'width 0.2s ease-in-out', ...style }}
        />
    </Tooltip>;
}
