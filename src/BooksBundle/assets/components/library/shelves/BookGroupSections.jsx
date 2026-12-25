import BookCard from "@BooksBundle/components/library/item/BookCard";
import { CardGrid } from "@BooksBundle/components/library/list/BookGrid";
import { useIsMobile } from "@BooksBundle/components/library/list/BooksToolbar";
import { CaretRightOutlined, FolderOutlined } from "@ant-design/icons";
import { Button, Checkbox, Flex, Select, Tag, theme as antdTheme, Typography } from "antd";
import React from "react";

// A label that shrinks with its container and ends in "…" instead of pushing it wider
const ELLIPSIS = { minWidth: 0, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' };

// An on-screen keyboard leaves less than this share of the window's height visible; the browser's bars leave more
const KEYBOARD_VIEWPORT_SHARE = 0.8;
// The keyboard has closed once the visible viewport stops resizing for this long
const KEYBOARD_SETTLE_MS = 100;
// Upper bound of the wait, for a browser that reports no resize
const KEYBOARD_MAX_WAIT_MS = 600;

/**
 * Runs `callback` once the on-screen keyboard is gone: at once when none is open (on a computer, or once the phone has
 * closed it), else when the visible viewport stops resizing, within KEYBOARD_MAX_WAIT_MS. A scroll started while the
 * keyboard is still open or closing does not happen: the phone keeps the field it was typing in on screen.
 *
 * @param {() => void} callback
 */
function afterKeyboardCloses(callback) {
    const viewport = window.visualViewport;
    if (!viewport || viewport.height >= window.innerHeight * KEYBOARD_VIEWPORT_SHARE) {
        callback();
        return;
    }
    let timer;
    const done = () => {
        clearTimeout(timer);
        viewport.removeEventListener('resize', onResize);
        callback();
    };
    const onResize = () => {
        clearTimeout(timer);
        timer = setTimeout(done, KEYBOARD_SETTLE_MS);
    };
    viewport.addEventListener('resize', onResize);
    timer = setTimeout(done, KEYBOARD_MAX_WAIT_MS);
}

/**
 * @typedef {Object} BookGroup a folder of books, as the shelf and "not in shelves" routes group them
 * @property {?string} name null for the books at the library root
 * @property {string} folder path of the folder in the library
 * @property {Object[]} books
 */

/**
 * The books of a shelf (or of "Not in shelves") in one section per folder, one below the other, so that every group
 * shows on a phone without tabs. With a single group there is no header at all. With more, each header folds its
 * section, and the top of the list jumps to a section: a row of chips (a long name ends in "…" within the width of
 * the page), or on a phone a searchable "Jump to…" select, which stays one line however many folders there are.
 *
 * While books are being selected each header has a checkbox for all the books of its folder and says how many of them
 * are selected, also when it is folded.
 *
 * @param {BookGroup[]} groups
 * @param {(group: BookGroup) => string} label
 * @param {(group: BookGroup) => React.ReactNode} [extra] buttons at the end of a header (e.g. "Create shelf")
 * @param {Object} [cardProps] props of every BookCard
 * @param {Set<number>} [missingFiles] the books without file (useFileCheck)
 * @param {import("@CoreBundle/components/selection/useSelection").Selection} selection of the books of every group
 * @param {boolean} [alwaysShowHeaders] a header (with `extra`) even for a single group
 */
export default function BookGroupSections({ groups, label, extra, cardProps = {}, missingFiles, selection, alwaysShowHeaders = false }) {
    const { token } = antdTheme.useToken();
    const isMobile = useIsMobile();
    const [folded, setFolded] = React.useState({});
    const sections = React.useRef({});
    const jumpSelect = React.useRef(null);

    // A range (shift+click) leaves out the folders folded in between: their books are not on screen. Read through a ref,
    // so that folding a folder does not render every card again
    const { toggle } = selection;
    const shown = React.useRef([]);
    shown.current = groups.filter(group => folded[group.folder] !== true).flatMap(group => group.books.map(book => book.id));
    const onSelect = React.useCallback((id, options) => toggle(id, { ...options, shown: shown.current }), [toggle]);

    const grid = group => <CardGrid>
        {group.books.map(book => <BookCard
            key={book.id}
            book={book}
            fileMissing={missingFiles?.has(book.id)}
            selecting={selection.selecting}
            selected={selection.keys.has(book.id)}
            onSelect={onSelect}
            {...cardProps}
        />)}
    </CardGrid>;

    if (groups.length === 1 && !alwaysShowHeaders) {
        return grid(groups[0]);
    }

    const jump = folder => {
        setFolded(previous => ({ ...previous, [folder]: false }));
        sections.current[folder]?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    // After a pick the select keeps the focus and clears its search, so a phone keeps its keyboard open and the field
    // on screen, which cancels the scroll: drop the focus (the keyboard closes), then scroll once it is gone
    const jumpFromSelect = folder => {
        jumpSelect.current?.blur();
        afterKeyboardCloses(() => jump(folder));
    };

    let jumpTo = null;
    if (groups.length > 1 && isMobile) {
        // Always empty (null shows the placeholder): picking the same folder again jumps again
        jumpTo = <Select
            ref={jumpSelect}
            value={null}
            placeholder="Jump to…"
            prefix={<FolderOutlined style={{ color: token.colorTextSecondary }}/>}
            options={groups.map(group => ({ value: group.folder, label: label(group), count: group.books.length }))}
            optionRender={option => <Flex align="center" justify="space-between" gap={8}>
                <span style={ELLIPSIS}>{option.label}</span>
                <Typography.Text type="secondary" style={{ fontSize: 12, flexShrink: 0 }}>{option.data.count}</Typography.Text>
            </Flex>}
            showSearch={{ optionFilterProp: 'label' }}
            onChange={jumpFromSelect}
            style={{ width: '100%' }}
        />;
    } else if (groups.length > 1) {
        jumpTo = <Flex gap={6} wrap>
            {groups.map(group => <Button
                key={group.folder}
                size="small"
                shape="round"
                title={label(group)}
                onClick={() => jump(group.folder)}
                style={{ maxWidth: '100%' }}
            >
                <span style={ELLIPSIS}>{label(group)}</span>
                <Typography.Text type="secondary" style={{ fontSize: 12, flexShrink: 0 }}>{group.books.length}</Typography.Text>
            </Button>)}
        </Flex>;
    }

    return <Flex vertical gap={20}>
        {jumpTo}
        {groups.map(group => {
            const isFolded = folded[group.folder] === true;
            const ids = group.books.map(book => book.id);
            const selected = ids.filter(id => selection.keys.has(id)).length;
            return <section key={group.folder} ref={element => { sections.current[group.folder] = element; }}
                            style={{ scrollMarginTop: 8 }}>
                <Flex
                    align="center"
                    gap={8}
                    style={{
                        paddingBottom: 8,
                        marginBottom: isFolded ? 0 : 12,
                        borderBottom: `${token.lineWidth}px ${token.lineType} ${token.colorBorderSecondary}`,
                    }}
                >
                    <Button
                        type="text"
                        size="small"
                        icon={<CaretRightOutlined rotate={isFolded ? 0 : 90}/>}
                        onClick={() => setFolded(previous => ({ ...previous, [group.folder]: !isFolded }))}
                        aria-label={isFolded ? 'Show the books' : 'Hide the books'}
                        aria-expanded={!isFolded}
                    />
                    {selection.selecting && <Checkbox
                        checked={selected === ids.length}
                        indeterminate={selected > 0 && selected < ids.length}
                        onChange={event => (event.target.checked ? selection.add(ids) : selection.remove(ids))}
                        aria-label={`Select the books of ${label(group)}`}
                    />}
                    <FolderOutlined style={{ color: token.colorTextSecondary }}/>
                    <Typography.Text strong ellipsis title={group.folder} style={{ flex: '0 1 auto', minWidth: 0 }}>
                        {label(group)}
                    </Typography.Text>
                    <Tag style={{ marginInlineEnd: 0 }}>{selected > 0 ? `${selected} / ${ids.length}` : ids.length}</Tag>
                    <div style={{ marginLeft: 'auto', flexShrink: 0 }}>{extra?.(group)}</div>
                </Flex>
                {!isFolded && grid(group)}
            </section>;
        })}
    </Flex>;
}
