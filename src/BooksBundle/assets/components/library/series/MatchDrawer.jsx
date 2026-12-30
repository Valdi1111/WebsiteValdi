import SeriesSearch from "@BooksBundle/components/library/series/SeriesSearch";
import { withLoadingMessage } from "@CoreBundle/api-utils";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { mangaBakaId } from "@CoreBundle/components/metadata/metadata";
import { App, Button, Drawer, Flex, Typography } from "antd";
import React from "react";

const { Text } = Typography;

const MANGABAKA = {
    name: 'MangaBaka', host: 'mangabaka.org', example: 'mangabaka.org/manga/1995', idOf: mangaBakaId, url: id => `https://mangabaka.org/${id}`,
};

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

    const choose = id => {
        onMatching(id ?? 'none');
        withLoadingMessage(() => match(id), message, {
            key: 'series-match',
            loadingContent: id === null ? 'Removing the match...' : 'Reading the data of the series...',
            successContent: id === null ? 'No match' : 'Matched',
        }).then(({ data }) => onMatched(data), () => {}).finally(() => onMatching(null));
    };

    return <SeriesSearch
        site={MANGABAKA}
        title={title}
        currentId={currentId}
        search={search}
        button={id => <Button loading={matching === id} disabled={matching !== null} onClick={() => choose(id)}>Match</Button>}
    >
        <Flex align="center" justify="space-between" gap={12}>
            <Text type="secondary">Without a match the site shows no data, and does not look for one by itself again.</Text>
            <Button loading={matching === 'none'} disabled={matching !== null} onClick={() => choose(null)}>No match</Button>
        </Flex>
    </SeriesSearch>;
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
