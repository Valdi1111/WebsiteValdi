import { errorDetail } from "@CoreBundle/api-utils";
import { formatCount } from "@CoreBundle/format-utils";
import { ROOT_ID } from "@CoreBundle/components/file-manager/address";
import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import FilesSelectionBar from "@CoreBundle/components/file-manager/files/FilesSelectionBar";
import useFileActions from "@CoreBundle/components/file-manager/files/useFileActions";
import SearchResultCard from "@CoreBundle/components/file-manager/search/SearchResultCard";
import { MIN_SEARCH_LENGTH } from "@CoreBundle/components/file-manager/search/searchText";
import { tagsOf } from "@CoreBundle/components/file-manager/tags/fileTags";
import useEscape from "@CoreBundle/components/selection/useEscape";
import useSelection from "@CoreBundle/components/selection/useSelection";
import { CheckSquareOutlined, CloseOutlined } from "@ant-design/icons";
import { Alert, Button, Card, Empty, Flex, Result, Spin, Switch, Tag, theme as antdTheme, Tooltip, Typography } from "antd";
import React from "react";
import "./SearchResults.css";

const { Text } = Typography;

/**
 * The results of the search, in place of the folder tree and the files table: a card for each file and folder.
 *
 * - A click shows a file in the preview (on a phone it opens the preview), a double click opens the file, as in the
 *   table; a folder opens with a click. The path of a card opens the folder the file is in.
 * - The search is of a text, of some tags (the entries that have all of them) or of both. The tags are in the header, with
 *   a cross that takes each one out.
 * - The whole file manager is searched, or only the open folder and what is below it.
 * - The admins can select several results, as the rows of the table: see FilesTable.
 * - Escape closes the search, the browser's back button too. What was open before is as it was left.
 */
export default function SearchResults() {
    const {
        query, tags, tagFilter, searchInFolder, search, closeSearch, searchResults,
        selectedFolder, selectedFile, setSelectedFile, setShowPreview,
        clipboard, readOnly, isMobile,
    } = useFileManager();
    const { open } = useFileActions();
    const { token } = antdTheme.useToken();

    const { status, entries, total, truncated, incomplete, missing, error, retry } = searchResults;
    const loading = status === 'loading';
    const shown = status === 'failed' || status === 'short' ? [] : entries;

    const selection = useSelection(shown, { scope: `${tagFilter.join()} ${searchInFolder ? selectedFolder.id : ROOT_ID} ${query ?? ''}`, ready: !loading });
    const selectable = !readOnly && (!isMobile || selection.selecting);
    useEscape(closeSearch, !selection.selecting);

    const words = React.useMemo(() => query?.split(' ') ?? [], [query]);
    const withTags = tagFilter.length === 1 ? 'this tag' : 'all of these tags';
    const keys = shown.map(entry => entry.id);

    const selects = event => selectable && (isMobile || event.ctrlKey || event.metaKey || event.shiftKey);

    const onClick = entry => event => {
        if (selects(event)) {
            selection.toggle(entry.id, { range: event.shiftKey, shown: keys });
            return;
        }
        if (entry.type === 'folder') {
            open(entry);
            return;
        }
        selection.setAnchor(entry.id);
        setSelectedFile(entry);
        if (isMobile) {
            setShowPreview(true);
        }
    };

    const onDoubleClick = entry => event => {
        // A folder is open since the first click
        if (!isMobile && !selects(event) && entry.type !== 'folder') {
            open(entry);
        }
    };

    let content;
    if (status === 'short') {
        content = <Empty description={`Type at least ${MIN_SEARCH_LENGTH} characters to search`}/>;
    } else if (status === 'failed') {
        content = <Result
            status="warning"
            title="The search did not work"
            subTitle={errorDetail(error)}
            extra={<>
                <Button type="primary" onClick={retry}>Try again</Button>
                {searchInFolder && <Button onClick={() => search({ inFolder: false })}>Search everywhere</Button>}
            </>}
        />;
    } else if (loading && entries.length === 0) {
        content = <Flex vertical align="center" gap={12} style={{ padding: 48 }}>
            <Spin size="large"/>
            <Text type="secondary">Searching…</Text>
        </Flex>;
    } else if (entries.length === 0) {
        content = <Empty
            description={<>
                <div>
                    {incomplete ? 'Nothing found so far' : 'No file or folder found'}
                    {query !== null && ` for “${query}”`}
                    {tagFilter.length > 0 && ` with ${withTags}`}
                </div>
                {query?.includes(' ') && <Text type="secondary">Every word has to be in the name or in a folder above it, and at least one in the name</Text>}
            </>}
        >
            {searchInFolder && <Button onClick={() => search({ inFolder: false })}>Search everywhere</Button>}
        </Empty>;
    } else {
        content = <Spin spinning={loading} delay={200}>
            <ul className="fm-results">
                {entries.map(entry => <SearchResultCard
                    key={entry.id}
                    entry={entry}
                    words={words}
                    shown={entry.id === selectedFile?.id}
                    selectable={selectable}
                    selected={selection.keys.has(entry.id)}
                    onSelect={event => selection.toggle(entry.id, { range: event.nativeEvent.shiftKey, shown: keys })}
                    onClick={onClick(entry)}
                    onDoubleClick={onDoubleClick(entry)}
                />)}
            </ul>
        </Spin>;
    }

    const bar = !readOnly && (selection.selecting || clipboard) && <FilesSelectionBar
        key={selection.selecting ? 'selection' : 'clipboard'}
        selection={selection}
        shown={shown}
        inResults
    />;

    return <Card
        style={{
            height: '100%',
            display: 'flex',
            flexDirection: 'column',
            '--fm-selected-bg': token.controlItemBgActive,
            '--fm-result-border': token.colorBorderSecondary,
            '--fm-result-active': token.colorPrimaryBorder,
        }}
        styles={{
            header: { height: 'auto', padding: isMobile ? '8px 10px' : '14px 16px', flexShrink: 0 },
            body: { flex: 1, minHeight: 0, display: 'flex', flexDirection: 'column', gap: 8, padding: 8 },
        }}
        title={<Flex align="center" gap={8} wrap>
            <Text strong style={{ fontSize: isMobile ? 15 : 16 }}>Search results</Text>
            {status === 'done' && <Tag color="blue" style={{ marginInlineEnd: 0 }}>
                {truncated ? `${entries.length} of ${total.toLocaleString()}` : total.toLocaleString()}
            </Tag>}
            {tagFilter.map(id => {
                const [tag] = tagsOf(tags, [id]);
                return <Tag
                    key={id}
                    color={tag?.color}
                    closable
                    onClose={() => search({ tags: tagFilter.filter(other => other !== id) })}
                    style={{ marginInlineEnd: 0, fontWeight: 'normal', maxWidth: '100%', overflow: 'hidden', textOverflow: 'ellipsis' }}
                >
                    {tag?.name ?? 'Deleted tag'}
                </Tag>;
            })}
            <Flex align="center" gap={8} style={{ marginInlineStart: 'auto', fontWeight: 'normal' }}>
                {selectedFolder.id !== ROOT_ID && <label
                    title={selectedFolder.id}
                    style={{ display: 'flex', alignItems: 'center', gap: 6, fontSize: 14, cursor: 'pointer' }}
                >
                    <Switch size="small" checked={searchInFolder} onChange={inFolder => search({ inFolder })}/>
                    In this folder
                </label>}
                {!readOnly && isMobile && <Button
                    icon={<CheckSquareOutlined/>}
                    type={selection.selecting ? 'primary' : 'default'}
                    disabled={shown.length === 0}
                    onClick={selection.selecting ? selection.stop : selection.start}
                    aria-label="Select files"
                    aria-pressed={selection.selecting}
                />}
                {!isMobile && <Tooltip title="Close the search">
                    <Button type="text" icon={<CloseOutlined/>} onClick={closeSearch} aria-label="Close the search"/>
                </Tooltip>}
            </Flex>
        </Flex>}
    >
        {/* Before the results for the keyboard, under them on screen, as in the table */}
        {bar && <div style={{ order: 1, flexShrink: 0 }}>{bar}</div>}
        <div style={{ flex: 1, minHeight: 0, overflowY: 'auto' }}>
            {status === 'done' && incomplete && <Alert
                type="warning"
                showIcon
                style={{ marginBottom: 8 }}
                title="The search took too long and stopped before it had looked everywhere: there may be more"
                action={<Button size="small" onClick={retry}>Try again</Button>}
            />}
            {content}
            {status === 'done' && missing > 0 && <Text type="secondary" style={{ display: 'block', padding: 12, textAlign: 'center' }}>
                {formatCount(missing, 'more item')} had {withTags}, but {missing === 1 ? 'is' : 'are'} no longer there: moved, renamed or deleted outside the file manager.
            </Text>}
            {status === 'done' && truncated && <Text type="secondary" style={{ display: 'block', padding: 12, textAlign: 'center' }}>
                These are the best {entries.length} of {total.toLocaleString()}. Add a word to find the others.
            </Text>}
        </div>
    </Card>;
}
