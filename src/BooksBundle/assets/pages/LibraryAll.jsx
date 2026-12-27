import usePageGap from "@CoreBundle/components/layout/usePageGap";
import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { useBookAdd } from "@BooksBundle/components/library/BookAddContext";
import BookCard from "@BooksBundle/components/library/item/BookCard";
import BookGrid from "@BooksBundle/components/library/list/BookGrid";
import SelectableBooksPage, { MissingBooksAlert, SelectBooksButton } from "@BooksBundle/components/library/list/BookSelection";
import SearchBox from "@BooksBundle/components/library/list/SearchBox";
import BooksToolbar, { CountTag } from "@BooksBundle/components/library/list/BooksToolbar";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { CardSizeSlider } from "@BooksBundle/components/library/list/useCardSize";
import useBookList from "@BooksBundle/components/library/list/useBookList";
import useFileCheck from "@BooksBundle/components/library/list/useFileCheck";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import useBulkAction from "@CoreBundle/components/selection/useBulkAction";
import useSelection from "@CoreBundle/components/selection/useSelection";
import {
    FileSearchOutlined,
    FilterOutlined,
    PlusOutlined,
    SortAscendingOutlined,
    SortDescendingOutlined,
} from "@ant-design/icons";
import { Alert, Badge, Button, Empty, Flex, Popover, Segmented, Select, Spin, Tag, Tooltip, Typography } from "antd";
import { useSearchParams } from "react-router";
import React from "react";

/** The sorts of GET …/books/all, with the direction each takes when none is chosen */
const SORTS = [
    { value: 'recent', label: 'Recently read', descending: true },
    { value: 'added', label: 'Recently added', descending: true },
    { value: 'title', label: 'Title', descending: false },
    { value: 'author', label: 'Author', descending: false },
    { value: 'series', label: 'Series', descending: false },
    { value: 'progress', label: 'Progress', descending: true },
    { value: 'path', label: 'File path', descending: false },
];

const STATUSES = [
    { value: '', label: 'All' },
    { value: 'unread', label: 'Unread' },
    { value: 'reading', label: 'Reading' },
    { value: 'read', label: 'Read' },
];

/**
 * Every book of the library, in a grid of cards loaded page by page (infinite scroll). The search, the sort, its
 * direction and the filters (reading status, shelf or no shelf) are applied by the server and kept in the URL
 * (?q=&sort=&order=&status=&shelf=), so the back button and a reload keep them. The default order is the books read
 * most recently first. Admins get "Add books" and "Check files" (useFileCheck).
 *
 * Several books can be selected, by every user, for the actions of useBookBulkActions. Only the books loaded so far:
 * a search, a filter or a sort starts the list over, and the selected books its first page does not have are no longer
 * selected.
 */
export default function LibraryAll() {
    const [searchParams, setSearchParams] = useSearchParams();
    // A value the server would refuse (a hand-edited URL) is ignored, as the controls show it
    const pick = (name, valid) => {
        const value = searchParams.get(name) ?? '';
        return valid(value) ? value : '';
    };
    const params = {
        q: searchParams.get('q') ?? '',
        sort: pick('sort', value => SORTS.some(s => s.value === value)) || 'recent',
        order: pick('order', value => value === 'asc' || value === 'desc'),
        status: pick('status', value => STATUSES.some(s => s.value === value)),
        shelf: pick('shelf', value => /^(none|[1-9]\d{0,9})$/.test(value)),
    };
    const { run, running, dialog } = useBulkAction();
    const {
        books, booksCount, totalCount, loading, loadingMore, hasMore, stalled, loadMore, reload, error,
    } = useBookList(params, { hold: running });
    const selection = useSelection(books);

    const api = useBackendApi();
    const isMobile = useIsMobile();
    const gap = usePageGap(12);
    const isAdmin = useIsBooksAdmin();
    const { openBookAdd } = useBookAdd();
    const { missingFiles, checking, checkFiles, forgetMissing } = useFileCheck();

    // The shelves of the filter, loaded once
    const [shelves, setShelves] = React.useState(null);
    React.useEffect(() => {
        api.shelves().get().then(res => setShelves(res.data.shelves), () => setShelves([]));
    }, [api]);

    const setParam = React.useCallback((name, value) => {
        setSearchParams(previous => {
            const next = new URLSearchParams(previous);
            if (value === '' || value === null || value === undefined) {
                next.delete(name);
            } else {
                next.set(name, value);
            }
            // A new sort starts with its own natural direction
            if (name === 'sort') {
                next.delete('order');
            }
            return next;
        }, { replace: true });
    }, [setSearchParams]);

    const onSearch = React.useCallback(value => setParam('q', value), [setParam]);

    // The sort and its direction stay
    const clearFilters = React.useCallback(() => setSearchParams(previous => {
        const next = new URLSearchParams(previous);
        ['q', 'status', 'shelf'].forEach(name => next.delete(name));
        return next;
    }, { replace: true }), [setSearchParams]);

    const sort = SORTS.find(s => s.value === params.sort) ?? SORTS[0];
    const descending = params.order ? params.order === 'desc' : sort.descending;
    const shelfName = id => id === 'none'
        ? 'Not in shelves'
        : shelves?.find(s => String(s.id) === id)?.name ?? `Shelf ${id}`;

    const activeFilters = [
        params.q && { key: 'q', label: `Search: ${params.q}` },
        params.status && { key: 'status', label: `Status: ${STATUSES.find(s => s.value === params.status)?.label ?? params.status}` },
        params.shelf && { key: 'shelf', label: `Shelf: ${shelfName(params.shelf)}` },
    ].filter(Boolean);
    const filterCount = (params.status ? 1 : 0) + (params.shelf ? 1 : 0);

    const filters = <Flex vertical gap={12} style={{ width: isMobile ? 'min(300px, 80vw)' : 300 }}>
        <div>
            <Typography.Text type="secondary" style={{ fontSize: 12 }}>Reading status</Typography.Text>
            <Segmented
                block
                options={STATUSES}
                value={params.status}
                onChange={value => setParam('status', value)}
            />
        </div>
        <div>
            <Typography.Text type="secondary" style={{ fontSize: 12 }}>Shelf</Typography.Text>
            <Select
                style={{ width: '100%' }}
                allowClear
                showSearch={{ optionFilterProp: 'label' }}
                placeholder="Any shelf"
                loading={shelves === null}
                value={params.shelf || undefined}
                onChange={value => setParam('shelf', value ?? '')}
                options={[
                    { value: 'none', label: 'Not in shelves' },
                    ...(shelves ?? []).map(s => ({ value: String(s.id), label: s.name })),
                ]}
            />
        </div>
        {isMobile && <div>
            <Typography.Text type="secondary" style={{ fontSize: 12 }}>Cover size</Typography.Text>
            <CardSizeSlider width="100%"/>
        </div>}
    </Flex>;

    let content;
    if (error && books.length === 0) {
        content = <Alert type="error" showIcon title="The books could not be loaded" description={error.message}/>;
    } else if (loading && books.length === 0) {
        content = <Flex justify="center" style={{ padding: 48 }}><Spin size="large"/></Flex>;
    } else if (books.length === 0) {
        content = totalCount === 0
            ? <Empty description="The library has no books yet">
                {isAdmin && <Button type="primary" icon={<PlusOutlined/>} onClick={() => openBookAdd()}>Add books</Button>}
            </Empty>
            : <Empty description="No book matches the search and filters">
                <Button onClick={clearFilters}>Clear search and filters</Button>
            </Empty>;
    } else {
        content = <Spin spinning={loading} delay={300}>
            {error && <Alert
                type="warning"
                showIcon
                closable
                style={{ marginBottom: gap }}
                title={error.kind === 'more' ? 'The next books could not be loaded' : 'The list could not be refreshed'}
                description={error.message}
            />}
            <MissingBooksAlert selection={selection} books={books} missingFiles={missingFiles} hasMore={hasMore}/>
            <BookGrid
                itemCount={books.length}
                hasMore={hasMore}
                loadingMore={loadingMore}
                stalled={stalled}
                loadMore={loadMore}
            >
                {books.map(book => <BookCard
                    key={book.id}
                    book={book}
                    fileMissing={missingFiles.has(book.id)}
                    selecting={selection.selecting}
                    selected={selection.keys.has(book.id)}
                    onSelect={selection.toggle}
                />)}
            </BookGrid>
        </Spin>;
    }

    return <SelectableBooksPage
        selection={selection}
        books={books}
        total={booksCount}
        run={run}
        reload={reload}
        forgetMissing={forgetMissing}
    >
        <title>All books</title>
        {dialog}
        <BooksToolbar
            title="All books"
            count={totalCount > 0 && <CountTag
                total={totalCount}
                filtered={activeFilters.length ? booksCount : null}
                compact={isMobile}
                noun="books"
            />}
            actions={<>
                <SelectBooksButton selection={selection} disabled={books.length === 0}/>
                {isAdmin && <>
                    <Tooltip title="Looks for the books whose file is no longer in the library">
                        <Button icon={<FileSearchOutlined/>} loading={checking} onClick={() => checkFiles()} aria-label="Check files">
                            {isMobile ? null : 'Check files'}
                        </Button>
                    </Tooltip>
                    <Button type="primary" icon={<PlusOutlined/>} onClick={() => openBookAdd()} aria-label="Add books">
                        {isMobile ? null : 'Add books'}
                    </Button>
                </>}
            </>}
        >
            <SearchBox
                value={params.q}
                onSearch={onSearch}
                placeholder="Search title, author, series, path"
            />
            <Flex gap={4}>
                <Select
                    value={sort.value}
                    onChange={value => setParam('sort', value)}
                    options={SORTS.map(({ value, label }) => ({ value, label }))}
                    style={{ width: isMobile ? 140 : 160 }}
                    aria-label="Sort by"
                />
                <Tooltip title={descending ? 'Descending' : 'Ascending'}>
                    <Button
                        icon={descending ? <SortDescendingOutlined/> : <SortAscendingOutlined/>}
                        onClick={() => setParam('order', descending ? 'asc' : 'desc')}
                        aria-label="Reverse the order"
                    />
                </Tooltip>
            </Flex>
            <Popover content={filters} trigger="click" placement="bottomRight" title={isMobile ? 'Filters and view' : 'Filters'}>
                <Badge count={filterCount} size="small">
                    <Button icon={<FilterOutlined/>}>Filters</Button>
                </Badge>
            </Popover>
            {!isMobile && <div style={{ marginLeft: 'auto' }}><CardSizeSlider/></div>}
        </BooksToolbar>
        {activeFilters.length > 0 && <Flex gap={6} wrap style={{ marginBottom: gap }}>
            {activeFilters.map(filter => <Tag key={filter.key} closable onClose={() => setParam(filter.key, '')}>
                {filter.label}
            </Tag>)}
            {activeFilters.length > 1 && <Button size="small" type="link" onClick={clearFilters}>
                Clear all
            </Button>}
        </Flex>}
        {content}
    </SelectableBooksPage>;
}
