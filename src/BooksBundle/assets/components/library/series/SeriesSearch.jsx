import ItemCover from "@BooksBundle/components/library/item/ItemCover";
import { errorDetail } from "@CoreBundle/api-utils";
import { readable } from "@CoreBundle/components/metadata/metadata";
import { formatCount } from "@CoreBundle/format-utils";
import { Alert, Empty, Flex, Input, Skeleton, Tag, Typography } from "antd";
import React from "react";

const { Text } = Typography;

function SeriesResult({ result, current, button }) {
    const { title, native_title: nativeTitle, type, year, status, authors = [], total_volumes: volumes, total_chapters: chapters, books_count: books, in_english: inEnglish, cover_url: coverUrl, url } = result;
    const details = [type && readable(type), year, status && readable(status), inEnglish === false && 'not in English'].filter(Boolean);
    const size = [(volumes ?? books) > 0 && formatCount(volumes ?? books, 'volume'), chapters && formatCount(chapters, 'chapter')].filter(Boolean);

    return <Flex gap={12} align="flex-start">
        <div className="books-card-cover" style={{ width: 72, flexShrink: 0 }}><ItemCover coverUrl={coverUrl} title={title}/></div>
        <div style={{ flex: 1, minWidth: 0, overflowWrap: 'anywhere' }}>
            <a href={url} target="_blank" rel="noreferrer">{title}</a> {current && <Tag color="green">Current</Tag>}
            {nativeTitle && <div><Text type="secondary">{nativeTitle}</Text></div>}
            <div>{details.join(', ')}</div>
            {size.length > 0 && <div>{size.join(', ')}</div>}
            {authors.length > 0 && <div><Text type="secondary">{authors.join(', ')}</Text></div>}
        </div>
        {button}
    </Flex>;
}

/**
 * @typedef {Object} SeriesSite a site with series, for SeriesSearch
 * @property {string} name
 * @property {string} host
 * @property {string} example the address of a series, with its number
 * @property {(text: string) => ?number} idOf the id in the address of a series, null for any other text
 * @property {(id: number) => string} url
 */

/**
 * A search of the series of another site, which starts with a title. The address of a series needs no search.
 *
 * @param {Object} props
 * @param {SeriesSite} props.site
 * @param {string} props.title
 * @param {?number} props.currentId the one that is chosen now
 * @param {(query: string) => Promise<{data: {results: Object[]}}>} props.search
 * @param {(id: number, title: ?string) => React.ReactNode} props.button of a result; an address has no title
 * @param {React.ReactNode} [props.children] between the search box and the results
 */
export default function SeriesSearch({ site, title, currentId, search, button, children }) {
    // {query, results, id, error}: the last search; `id` is the one of an address, which needs no search
    const [found, setFound] = React.useState(null);
    // Only the answer to the last search is used
    const sequence = React.useRef(0);

    const find = text => {
        const query = text.trim();
        const request = ++sequence.current;
        const id = site.idOf(query);
        if (query === '' || id !== null) {
            setFound({ results: [], id });
            return;
        }
        setFound(null);
        const answer = result => request === sequence.current && setFound({ results: [], id: null, ...result });
        search(query).then(({ data }) => answer({ results: data.results }), err => answer({ error: errorDetail(err) }));
    };
    React.useEffect(() => find(title), []);

    let content;
    if (found === null) {
        content = <Skeleton active/>;
    } else if (found.error) {
        content = <Alert type="error" showIcon title="The search failed" description={found.error}/>;
    } else if (found.id !== null) {
        content = <Flex align="center" justify="space-between" gap={12}>
            <a href={site.url(found.id)} target="_blank" rel="noreferrer">Series {found.id} of {site.name}</a>
            {button(found.id, null)}
        </Flex>;
    } else if (found.results.length === 0) {
        content = <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description={`No series found. Try the original title, or paste the address of its page with its number, such as ${site.example}`}/>;
    } else {
        content = found.results.map(result => <SeriesResult
            key={result.id}
            result={result}
            current={result.id === currentId}
            button={button(result.id, result.title)}
        />);
    }

    const placeholder = `Title, or address on ${site.host}`;
    return <Flex vertical gap={16}>
        <Input.Search
            defaultValue={title}
            enterButton
            loading={found === null}
            onSearch={find}
            placeholder={placeholder}
            aria-label={placeholder}
        />
        {children}
        {content}
    </Flex>;
}
