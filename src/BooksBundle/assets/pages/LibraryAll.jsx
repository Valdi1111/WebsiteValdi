import usePageGap from "@CoreBundle/components/layout/usePageGap";
import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { useBookAdd } from "@BooksBundle/components/library/BookAddContext";
import BookCard from "@BooksBundle/components/library/item/BookCard";
import useRefreshMetadata from "@BooksBundle/components/library/item/useRefreshMetadata";
import useRelinkBook from "@BooksBundle/components/library/item/useRelinkBook";
import BookGrid from "@BooksBundle/components/library/list/BookGrid";
import SelectableBooksPage, { SelectBooksButton, SelectMissingButton } from "@BooksBundle/components/library/list/BookSelection";
import { ActiveFilters, FilterField, ListControls, SortControl } from "@BooksBundle/components/library/list/ListFilters";
import MetadataFilters from "@BooksBundle/components/library/list/MetadataFilters";
import SearchBox from "@BooksBundle/components/library/list/SearchBox";
import BooksToolbar, { CountTag } from "@BooksBundle/components/library/list/BooksToolbar";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import useBookList from "@BooksBundle/components/library/list/useBookList";
import useFileCheck from "@BooksBundle/components/library/list/useFileCheck";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import { filterFields, filterTags, readFilters, SHELF_FILTERS, valuesOf } from "@CoreBundle/components/metadata/metadataFilters";
import useBulkAction from "@CoreBundle/components/selection/useBulkAction";
import useSelection from "@CoreBundle/components/selection/useSelection";
import { FileSearchOutlined, PlusOutlined, RedoOutlined } from "@ant-design/icons";
import { Alert, Button, Empty, Flex, Segmented, Select, Spin, Tooltip } from "antd";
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

const MISSING_STATUS = 'missing';
/** The states of the server (BookReadStatus); "Missing" is there only when some are */
const STATUSES = [
    { value: '', label: 'All' },
    { value: 'unread', label: 'Unread' },
    { value: 'reading', label: 'Reading' },
    { value: 'read', label: 'Read' },
];

/**
 * Every book of the library, in a grid of cards loaded page by page (infinite scroll). The search, the sort, its
 * direction and the filters (reading status, shelf or no shelf, and the ones of metadataFilters.js, which are about the
 * shelf of a book) are applied by the server and kept in the URL (?q=&sort=&order=&status=&shelf=&genre=&author=
 * &series_status=&content_rating=&licensed=), so the back button and a reload keep them. The default order is the books
 * read most recently first. Admins get "Add books", "Check files" (useFileCheck) and "Refresh metadata" (useRefreshMetadata), and
 * "Relink" for the books that are gone from the disk (useRelinkBook).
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
    const metadata = readFilters(SHELF_FILTERS, searchParams);
    const params = {
        q: searchParams.get('q') ?? '',
        sort: pick('sort', value => SORTS.some(s => s.value === value)) || 'recent',
        order: pick('order', value => value === 'asc' || value === 'desc'),
        status: pick('status', value => value === MISSING_STATUS || STATUSES.some(s => s.value === value)),
        shelf: pick('shelf', value => /^(none|[1-9]\d{0,9})$/.test(value)),
        ...metadata,
    };
    const { run, running, dialog } = useBulkAction();
    const {
        books, booksCount, totalCount, missingCount, loading, loadingMore, hasMore, stalled, loadMore, reload, error,
    } = useBookList(params, { hold: running });
    const selection = useSelection(books);

    const api = useBackendApi();
    const isMobile = useIsMobile();
    const gap = usePageGap(12);
    const isAdmin = useIsBooksAdmin();
    const { openBookAdd } = useBookAdd();
    const { checking, checkFiles } = useFileCheck(reload);
    const refreshMetadata = useRefreshMetadata();
    const { relinkBook, relinkDrawer } = useRelinkBook(reload);

    // The shelves of the filter, and the values of their metadata, loaded once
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
        ['q', 'status', 'shelf', ...SHELF_FILTERS].forEach(name => next.delete(name));
        return next;
    }, { replace: true }), [setSearchParams]);

    const sort = SORTS.find(s => s.value === params.sort) ?? SORTS[0];
    const descending = params.order ? params.order === 'desc' : sort.descending;
    const shelfName = id => id === 'none'
        ? 'Not in shelves'
        : shelves?.find(s => String(s.id) === id)?.name ?? `Shelf ${id}`;

    const statuses = missingCount > 0 || params.status === MISSING_STATUS
        ? [...STATUSES, { value: MISSING_STATUS, label: 'Missing' }]
        : STATUSES;
    const activeFilters = [
        params.q && { key: 'q', label: `Search: ${params.q}` },
        params.status && { key: 'status', label: `Reading status: ${statuses.find(s => s.value === params.status).label}` },
        params.shelf && { key: 'shelf', label: `Shelf: ${shelfName(params.shelf)}` },
        ...filterTags(metadata),
    ].filter(Boolean);
    const metadataFields = filterFields(metadata, valuesOf(shelves ?? []));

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
            <SelectMissingButton selection={selection} books={books}/>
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
                    selecting={selection.selecting}
                    selected={selection.keys.has(book.id)}
                    onSelect={selection.toggle}
                    onRefresh={refreshMetadata}
                    onRelink={relinkBook}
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
    >
        <title>All books</title>
        {dialog}
        {relinkDrawer}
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
                    <Tooltip title="Refresh metadata of the whole library">
                        <Button icon={<RedoOutlined/>} disabled={totalCount === 0} onClick={() => refreshMetadata('the library', {})} aria-label="Refresh metadata"/>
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
            <ListControls
                main={<SortControl
                    sorts={SORTS}
                    value={sort.value}
                    descending={descending}
                    onSort={value => setParam('sort', value)}
                    onOrder={value => setParam('order', value)}
                />}
                count={activeFilters.filter(({ key }) => key !== 'q').length}
                width={340}
                coverSize
            >
                <FilterField label="Reading status">
                    <Segmented
                        block
                        // As wide as their names: five of the same width are too narrow on a phone
                        styles={{ item: { flex: '1 1 auto' } }}
                        options={statuses}
                        value={params.status}
                        onChange={value => setParam('status', value)}
                    />
                </FilterField>
                <FilterField label="Shelf">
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
                </FilterField>
                {metadataFields.length > 0 && <MetadataFilters fields={metadataFields} onChange={setParam}/>}
            </ListControls>
        </BooksToolbar>
        <ActiveFilters filters={activeFilters} onRemove={setParam} onClear={clearFilters}/>
        {content}
    </SelectableBooksPage>;
}
