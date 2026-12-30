import ItemCover from "@BooksBundle/components/library/item/ItemCover";
import { errorDetail, withLoadingMessage } from "@CoreBundle/api-utils";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { mangaBakaId, readable } from "@CoreBundle/components/metadata/metadata";
import { Alert, App, Button, Drawer, Empty, Flex, Input, Skeleton, Tag, Typography } from "antd";
import React from "react";

const { Text } = Typography;

function MatchResult({ result, current, button }) {
    const { title, native_title: nativeTitle, type, year, status, authors, total_chapters: chapters, cover_url: coverUrl, url } = result;

    return <Flex gap={12} align="flex-start">
        <div className="books-card-cover" style={{ width: 72, flexShrink: 0 }}><ItemCover coverUrl={coverUrl} title={title}/></div>
        <div style={{ flex: 1, minWidth: 0, overflowWrap: 'anywhere' }}>
            <a href={url} target="_blank" rel="noreferrer">{title}</a> {current && <Tag color="green">Current</Tag>}
            {nativeTitle && <div><Text type="secondary">{nativeTitle}</Text></div>}
            <div>{[type && readable(type), year, status && readable(status), chapters && `${chapters} chapters`].filter(Boolean).join(', ')}</div>
            {authors.length > 0 && <div><Text type="secondary">{authors.join(', ')}</Text></div>}
        </div>
        {button}
    </Flex>;
}

/**
 * The content of the drawer, new at each opening
 *
 * @param {Object} props `title`, `currentId`, `search` and `match` of MatchDrawer
 * @param {?number|'none'} props.matching the id being matched, 'none' for "No match"
 * @param {(matching: ?number|'none') => void} props.onMatching
 * @param {(data: Object) => void} props.onMatched
 */
function MatchSearch({ title, currentId, search, match, matching, onMatching, onMatched }) {
    const { message } = App.useApp();
    // {query, results, id, error}: the last search; `id` is the one of an address, which needs no search
    const [found, setFound] = React.useState(null);
    // Only the answer to the last search is used
    const sequence = React.useRef(0);

    const find = text => {
        const query = text.trim();
        const request = ++sequence.current;
        const id = mangaBakaId(query);
        if (query === '' || id !== null) {
            setFound({ results: [], id });
            return;
        }
        setFound(null);
        const answer = result => request === sequence.current && setFound({ results: [], id: null, ...result });
        search(query).then(({ data }) => answer({ results: data.results }), err => answer({ error: errorDetail(err) }));
    };
    React.useEffect(() => find(title), []);

    const choose = id => {
        onMatching(id ?? 'none');
        withLoadingMessage(() => match(id), message, {
            key: 'series-match',
            loadingContent: id === null ? 'Removing the match...' : 'Reading the data of the series...',
            successContent: id === null ? 'No match' : 'Matched',
        }).then(({ data }) => onMatched(data), () => {}).finally(() => onMatching(null));
    };
    const matchButton = id => <Button loading={matching === id} disabled={matching !== null} onClick={() => choose(id)}>Match</Button>;

    let content;
    if (found === null) {
        content = <Skeleton active/>;
    } else if (found.error) {
        content = <Alert type="error" showIcon title="The search failed" description={found.error}/>;
    } else if (found.id !== null) {
        content = <Flex align="center" justify="space-between" gap={12}>
            <a href={`https://mangabaka.org/${found.id}`} target="_blank" rel="noreferrer">Series {found.id} of MangaBaka</a>
            {matchButton(found.id)}
        </Flex>;
    } else if (found.results.length === 0) {
        content = <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="No series found. Try the original title, or paste the address of its page with its number, such as mangabaka.org/manga/1995"/>;
    } else {
        content = found.results.map(result => <MatchResult
            key={result.id}
            result={result}
            current={result.id === currentId}
            button={matchButton(result.id)}
        />);
    }

    return <Flex vertical gap={16}>
        <Input.Search
            defaultValue={title}
            enterButton
            loading={found === null}
            onSearch={find}
            placeholder="Title, or address on mangabaka.org"
            aria-label="Title, or address on mangabaka.org"
        />
        <Flex align="center" justify="space-between" gap={12}>
            <Text type="secondary">Without a match the site shows no data, and does not look for one by itself again.</Text>
            <Button loading={matching === 'none'} disabled={matching !== null} onClick={() => choose(null)}>No match</Button>
        </Flex>
        {content}
    </Flex>;
}

/**
 * "Match": the series of MangaBaka the data come from. The new data are read at once, and the drawer cannot be closed
 * meanwhile.
 *
 * @param {Object} props
 * @param {string} props.title of the series, which is searched when the drawer opens
 * @param {?number} props.currentId the id of its match
 * @param {(query: string) => Promise<{data: {results: Object[]}}>} props.search
 * @param {(id: ?number) => Promise<{data: Object}>} props.match null for no match
 * @param {boolean} props.open
 * @param {() => void} props.onClose
 * @param {(data: Object) => void} props.onSaved gets what `match` answered
 */
export default function MatchDrawer({ title, currentId, search, match, open, onClose, onSaved }) {
    const { size, resizable } = useDrawerSize("min(720px, 95vw)");
    const [matching, setMatching] = React.useState(null);

    return <Drawer
        open={open}
        title={`Match “${title}”`}
        placement="right"
        size={size}
        resizable={resizable}
        destroyOnHidden
        onClose={() => matching === null && onClose()}
    >
        <MatchSearch
            title={title}
            currentId={currentId}
            search={search}
            match={match}
            matching={matching}
            onMatching={setMatching}
            onMatched={data => {
                onClose();
                onSaved(data);
            }}
        />
    </Drawer>;
}
