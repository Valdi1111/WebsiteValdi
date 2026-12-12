import BookCard from "@BooksBundle/components/library/item/BookCard";
import { CardGrid } from "@BooksBundle/components/library/list/BookGrid";
import { CaretRightOutlined, FolderOutlined } from "@ant-design/icons";
import { Button, Flex, Tag, theme as antdTheme, Typography } from "antd";
import React from "react";

/**
 * @typedef {Object} BookGroup a folder of books, as the shelf and "not in shelves" routes group them
 * @property {?string} name null for the books at the library root
 * @property {string} folder path of the folder in the library
 * @property {Object[]} books
 */

/**
 * The books of a shelf (or of "Not in shelves") in one section per folder, one below the other, so that every group
 * shows on a phone without tabs. With a single group there is no header at all. With more, a row of chips at the
 * top jumps to a section, and each header folds its section.
 *
 * @param {BookGroup[]} groups
 * @param {(group: BookGroup) => string} label
 * @param {(group: BookGroup) => React.ReactNode} [extra] buttons at the end of a header (e.g. "Create shelf")
 * @param {Object} [cardProps] props of every BookCard
 * @param {boolean} [alwaysShowHeaders] a header (with `extra`) even for a single group
 */
export default function BookGroupSections({ groups, label, extra, cardProps = {}, alwaysShowHeaders = false }) {
    const { token } = antdTheme.useToken();
    const [folded, setFolded] = React.useState({});
    const sections = React.useRef({});

    const grid = group => <CardGrid>
        {group.books.map(book => <BookCard key={book.id} book={book} {...cardProps}/>)}
    </CardGrid>;

    if (groups.length === 1 && !alwaysShowHeaders) {
        return grid(groups[0]);
    }

    const jump = folder => {
        setFolded(previous => ({ ...previous, [folder]: false }));
        sections.current[folder]?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    return <Flex vertical gap={20}>
        {groups.length > 1 && <Flex gap={6} wrap>
            {groups.map(group => <Button key={group.folder} size="small" shape="round" onClick={() => jump(group.folder)}>
                {label(group)}
                <Typography.Text type="secondary" style={{ fontSize: 12 }}>{group.books.length}</Typography.Text>
            </Button>)}
        </Flex>}
        {groups.map(group => {
            const isFolded = folded[group.folder] === true;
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
                    <FolderOutlined style={{ color: token.colorTextSecondary }}/>
                    <Typography.Text strong ellipsis title={group.folder} style={{ flex: '0 1 auto', minWidth: 0 }}>
                        {label(group)}
                    </Typography.Text>
                    <Tag style={{ marginInlineEnd: 0 }}>{group.books.length}</Tag>
                    <div style={{ marginLeft: 'auto', flexShrink: 0 }}>{extra?.(group)}</div>
                </Flex>
                {!isFolded && grid(group)}
            </section>;
        })}
    </Flex>;
}
