import BookCard from "@BooksBundle/components/library/item/BookCard";
import { CardGrid } from "@BooksBundle/components/library/list/BookGrid";
import { SectionAbout, SectionFacts } from "@BooksBundle/components/library/shelves/ShelfSection";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { CaretRightOutlined, FolderOutlined } from "@ant-design/icons";
import { Button, Checkbox, Dropdown, Flex, Grid, Tag, theme as antdTheme, Typography } from "antd";
import React from "react";

// A label that shrinks with its container and ends in "…" instead of pushing it wider
const ELLIPSIS = { minWidth: 0, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' };

/**
 * @typedef {Object} BookGroup a folder of books, as the shelf and "not in shelves" routes group them
 * @property {?string} name null for the books at the library root
 * @property {string} folder path of the folder in the library
 * @property {?Object} [part] what is known of a sub-folder of a shelf, null for the books right in the folder of the shelf
 * @property {Object[]} books
 */

/**
 * On a phone, the button of the toolbar that lists the folders and jumps to one of them.
 *
 * @param {BookGroup[]} groups
 * @param {(group: BookGroup) => string} label
 * @param {(folder: string) => void} onJump see the ref of BookGroupSections
 */
export function JumpButton({ groups, label, onJump }) {
    // Only the centered placement is moved back inside the screen
    return <Dropdown trigger={['click']} placement="bottom" menu={{
        style: { maxHeight: '60dvh', overflowY: 'auto' },
        items: groups.map(group => ({
            key: group.folder,
            label: <Flex align="center" justify="space-between" gap={12} style={{ maxWidth: 'calc(100vw - 60px)' }}>
                <span style={ELLIPSIS}>{label(group)}</span>
                <Typography.Text type="secondary" style={{ fontSize: 12, flexShrink: 0 }}>{group.books.length}</Typography.Text>
            </Flex>,
        })),
        onClick: ({ key }) => onJump(key),
    }}>
        <Button icon={<FolderOutlined/>} aria-label="Jump to a folder"/>
    </Dropdown>;
}

/**
 * The books of a shelf (or of "Not in shelves") in one section per folder, one below the other, so that every group
 * shows on a phone without tabs. With a single group there is no header at all. With more, each header folds its
 * section, and the top of the list jumps to a section: a row of chips (a long name ends in "…" within the width of
 * the page), or on a phone the JumpButton of the toolbar, which stays small however many folders there are.
 *
 * The header of a sub-folder of a shelf also says what is known of its series (SectionFacts), on a phone or a tablet in a
 * second row, and its description is below it (SectionAbout).
 *
 * While books are being selected each header has a checkbox for all the books of its folder and says how many of them
 * are selected, also when it is folded.
 *
 * @param {React.Ref<{jump: (folder: string) => void}>} [ref]
 * @param {BookGroup[]} groups
 * @param {(group: BookGroup) => string} label
 * @param {?Object} [shelf] the one of the groups, as GET /shelves/{shelf} answers it
 * @param {(group: BookGroup) => React.ReactNode} [extra] buttons at the end of a header (e.g. "Create shelf")
 * @param {Object} [cardProps] props of every BookCard
 * @param {import("@CoreBundle/components/selection/useSelection").Selection} selection of the books of every group
 * @param {boolean} [alwaysShowHeaders] a header (with `extra`) even for a single group
 */
export default function BookGroupSections({ ref, groups, label, shelf = null, extra, cardProps = {}, selection, alwaysShowHeaders = false }) {
    const { token } = antdTheme.useToken();
    const isMobile = useIsMobile();
    // On a phone or a tablet, as the tags of BooksToolbar
    const factsBelow = Grid.useBreakpoint().xl === false;
    const [folded, setFolded] = React.useState({});
    const sections = React.useRef({});

    // A range (shift+click) leaves out the folders folded in between: their books are not on screen. Read through a ref,
    // so that folding a folder does not render every card again
    const { toggle } = selection;
    const shown = React.useRef([]);
    shown.current = groups.filter(group => folded[group.folder] !== true).flatMap(group => group.books.map(book => book.id));
    const onSelect = React.useCallback((id, options) => toggle(id, { ...options, shown: shown.current }), [toggle]);

    const jump = folder => {
        setFolded(previous => ({ ...previous, [folder]: false }));
        sections.current[folder]?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };
    React.useImperativeHandle(ref, () => ({ jump }), []);

    const grid = group => <CardGrid>
        {group.books.map(book => <BookCard
            key={book.id}
            book={book}
            selecting={selection.selecting}
            selected={selection.keys.has(book.id)}
            onSelect={onSelect}
            seriesName={group.part?.ranobedb?.title}
            {...cardProps}
        />)}
    </CardGrid>;

    if (groups.length === 1 && !alwaysShowHeaders) {
        return grid(groups[0]);
    }

    return <Flex vertical gap={20}>
        {groups.length > 1 && !isMobile && <Flex gap={6} wrap>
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
        </Flex>}
        {groups.map(group => {
            const isFolded = folded[group.folder] === true;
            const ids = group.books.map(book => book.id);
            const selected = ids.filter(id => selection.keys.has(id)).length;
            const facts = group.part && <SectionFacts shelf={shelf} group={group}/>;
            return <section key={group.folder} ref={element => { sections.current[group.folder] = element; }}
                            style={{ scrollMarginTop: 8 }}>
                <div
                    style={{
                        paddingBottom: 8,
                        marginBottom: isFolded ? 0 : 12,
                        borderBottom: `${token.lineWidth}px ${token.lineType} ${token.colorBorderSecondary}`,
                    }}
                >
                    <Flex align="center" gap={8}>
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
                        {!factsBelow && facts}
                        <div style={{ marginLeft: 'auto', flexShrink: 0 }}>{extra?.(group)}</div>
                    </Flex>
                    {factsBelow && facts && <Flex align="center" gap="4px 8px" wrap style={{ marginTop: 4 }}>{facts}</Flex>}
                </div>
                {!isFolded && group.part && <SectionAbout part={group.part}/>}
                {!isFolded && grid(group)}
            </section>;
        })}
    </Flex>;
}
