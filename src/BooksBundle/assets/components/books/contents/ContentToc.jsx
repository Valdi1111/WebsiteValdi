import { useBook } from "@BooksBundle/components/books/BookContext";
import { ConfigProvider, theme as antdTheme, Tree } from "antd";
import React from "react";

/** The keys of the entries, with the ones inside them */
const keysOf = entries => entries.flatMap(({ key, children }) => [key, ...keysOf(children)]);

/**
 * The contents of the book. Each time they are shown, the entries around the current chapter are unfolded and it is in
 * the middle of the list.
 *
 * @param {boolean} shown whether the drawer is open on this tab
 */
export default function ContentToc({ shown }) {
    const { token: { colorBgElevated } } = antdTheme.useToken();
    const { navigation, navigateTo, chapter, setContentsDrawerOpen } = useBook();

    /**
     * Navigate to chapter, ignore if href is null (section with chapters)
     */
    const onSelect = React.useCallback((selectedKeys, e) => {
        if (!e.node.href) {
            return;
        }
        navigateTo(e.node.href);
        setContentsDrawerOpen(false);
    }, [navigateTo, setContentsDrawerOpen]);

    const chapters = React.useMemo(() => {
        function transformChapters(c = []) {
            if (!Array.isArray(c)) {
                return [];
            }
            return c.map(i => ({
                ...i,
                key: i.id ?? i.href ?? Math.random().toString(),
                selectable: !!i.href,
                children: transformChapters(i.subitems || []),
            }));
        }
        return transformChapters(navigation);
    }, [navigation]);

    // What the reader has folded; everything else is unfolded
    const [folded, setFolded] = React.useState([]);
    // A new tree each time, which is unfolded at once: one that moves would not know where the chapter ends up
    const [opening, setOpening] = React.useState(0);
    React.useEffect(() => {
        if (shown) {
            const around = entry => keysOf(entry.children).includes(chapter?.id);
            const parents = entries => entries.filter(around).flatMap(entry => [entry.key, ...parents(entry.children)]);
            const unfolded = parents(chapters);
            setFolded(keys => keys.filter(key => !unfolded.includes(key)));
            setOpening(count => count + 1);
        }
    }, [shown, chapters]);

    const listRef = React.useRef(null);
    React.useEffect(() => {
        const current = listRef.current?.querySelector('.ant-tree-treenode-selected');
        const scroller = current?.closest('.ant-tabs-content-holder');
        if (scroller) {
            const [item, area] = [current, scroller].map(element => element.getBoundingClientRect());
            scroller.scrollTop += item.top - area.top - (area.height - item.height) / 2;
        }
    }, [opening]);

    return (
        <ConfigProvider
            theme={{
                components: {
                    Tree: {
                        titleHeight: 32,
                    },
                },
            }}
        >
            <div ref={listRef}>
                <Tree
                    key={opening}
                    showLine={true}
                    selectedKeys={chapter?.id === undefined ? [] : [chapter.id]}
                    onSelect={onSelect}
                    treeData={chapters}
                    fieldNames={{ title: 'label', key: 'key', children: 'children' }}
                    expandedKeys={keysOf(chapters).filter(key => !folded.includes(key))}
                    defaultExpandParent={false}
                    onExpand={keys => setFolded(keysOf(chapters).filter(key => !keys.includes(key)))}
                    blockNode
                    styles={{
                        root: {
                            backgroundColor: colorBgElevated,
                            paddingRight: 16,
                        },
                    }}
                />
            </div>
        </ConfigProvider>
    );
}
