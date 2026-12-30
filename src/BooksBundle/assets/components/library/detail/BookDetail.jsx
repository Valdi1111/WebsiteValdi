import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import useBookActions from "@BooksBundle/components/library/item/useBookActions";
import useRefreshMetadata from "@BooksBundle/components/library/item/useRefreshMetadata";
import { useNewCovers } from "@BooksBundle/components/live/useBookUpdates";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import missingCoverUrl from "@BooksBundle/images/books-missing-cover.png";
import { useActivityChange } from "@CoreBundle/components/activity/ActivityProvider";
import {
    CopyableValue,
    DetailDescriptions,
    DetailLayout,
    DetailSection,
} from "@CoreBundle/components/detail/DetailDrawer";
import useWidth from "@CoreBundle/components/detail/useWidth";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { BookOutlined, DeleteOutlined, DownloadOutlined, EditOutlined, ReadOutlined, RedoOutlined } from "@ant-design/icons";
import { Alert, App, Button, Col, Flex, Image, Row, Spin, Tag, Typography } from "antd";
import dayjs from "dayjs";
import React from "react";
import { useNavigate } from "react-router";

const { Text } = Typography;

/** MARC relator codes shown in their own row; the other roles go to "Other contributors" */
const ROLES = {
    ill: 'Illustration',
    trl: 'Translation',
    edt: 'Editing',
};

/**
 * Rows for the people of the book other than its authors (the "Authors" row), grouped by role.
 * @param {Array<{name: string, role: ?string, kind: string}>|null} creators
 * @returns {Array<Object>}
 */
function peopleItems(creators) {
    const groups = {};
    const others = [];
    for (const person of creators ?? []) {
        if (person.kind === 'creator' && (person.role === 'aut' || person.role === null)) {
            continue;
        }
        if (ROLES[person.role]) {
            (groups[person.role] ??= []).push(person.name);
        } else {
            others.push(person.role ? `${person.name} (${person.role})` : person.name);
        }
    }
    const items = Object.keys(ROLES)
        .filter(role => groups[role])
        .map(role => ({ key: `role-${role}`, label: ROLES[role], children: groups[role].join(', ') }));
    if (others.length) {
        items.push({ key: 'role-others', label: 'Other contributors', children: others.join(', ') });
    }
    return items;
}

/**
 * Series name with the volume number ("1.00" from the database shows as "1")
 * @param {?string} series
 * @param {?string} index
 * @returns {?string}
 */
function seriesLabel(series, index) {
    if (!series) {
        return null;
    }
    return index != null ? `${series} #${Number(index)}` : series;
}

/**
 * What is said of a book whose file cannot be read, by file_status (none for "available"). Deleting removes only the
 * record of the book, with the position, bookmarks and notes of every reader: right for a file that is gone for good,
 * a loss for one on a disk that will be mounted again.
 */
const FILE_PROBLEMS = {
    missing: {
        tag: 'Not on the disk',
        color: 'error',
        text: "The .epub is no longer at the path below: it was moved, renamed or deleted. Put it back and the book works again, with every reader's position, bookmarks and notes.",
        adminText: "If it was moved or renamed, press “Check files”: Relink in the menu of the book then gives it the new file. If it is gone for good, Delete removes the book from the library.",
    },
    library_unavailable: {
        tag: 'Library unavailable',
        color: 'warning',
        text: "The folder of the library cannot be reached: its disk may not be mounted. The file is probably still there.",
        adminText: "Do not delete the book for this: mount the disk and check again.",
        deleteWarning: "The library cannot be reached now, but the file is probably still there. Deleting the book also deletes every reader's position, bookmarks and notes.",
    },
};

/** Below this width the cover goes above the descriptions: beside it, a date with the time does not fit on one line */
const isCoverAbove = width => width < 576;

/**
 * A value of the descriptions, or a grey "-" when the book has none
 */
function valueOrDash(value) {
    return value === null || value === undefined || value === '' ? <Text type="secondary">-</Text> : value;
}

/**
 * The cover of the detail, in a 2:3 box that keeps its place while the image loads.
 *
 * - Without a cover (the file has none, or the worker has not made the thumbnail yet) it shows the "missing cover"
 *   picture.
 * - With one, a spinner covers the box until the thumbnail has loaded. A thumbnail that fails to load is replaced by the
 *   "missing cover" picture.
 * - A click opens the preview of the original image (GET …/cover), with zoom and rotation.
 *
 * @param {?string} coverUrl the books_cover thumbnail
 * @param {string} fullUrl the original cover image
 */
function BookDetailCover({ coverUrl, fullUrl }) {
    const box = { width: '100%', aspectRatio: '2 / 3' };
    const image = { width: '100%', height: '100%', objectFit: 'contain' };

    if (!coverUrl) {
        return <div style={box}>
            <img style={image} src={missingCoverUrl} alt="No cover"/>
        </div>;
    }

    return <div style={box}>
        <Image
            // A new URL (another book, or a cover changed by a refresh) starts its own loading state
            key={coverUrl}
            src={coverUrl}
            alt="Book cover"
            fallback={missingCoverUrl}
            placeholder={
                <Flex style={{ width: '100%', height: '100%' }} vertical justify="center" align="center" gap={8}>
                    <Spin/>
                    <Text type="secondary">Loading cover…</Text>
                </Flex>
            }
            preview={{ src: fullUrl, cover: 'Full size' }}
            styles={{ root: { width: '100%', height: '100%' }, image }}
        />
    </div>;
}

/**
 * Detail of one book in the drawer of the library pages ("About this book", opened from the info icon of a card):
 * the cover, the authors and the other people with their role, series, publisher, language, dates, then the file
 * (path, identifier, rights). The header carries the actions: Read, Download (the .epub file), and for the admins
 * Edit EPUB, Refresh metadata and Delete.
 *
 * When the file cannot be read (file_status) a tag and a message say why, and only Delete still works; "Check again"
 * reads the detail again.
 *
 * @param {number} id
 * @param {() => void} onClose closes the drawer (after Delete)
 */
export default function BookDetail({ id, onClose }) {
    const [data, setData] = React.useState(null);
    const [error, setError] = React.useState(null);
    // Bumped at the end of a refresh of the metadata, when the cover is made, and by "Check again"
    const [version, setVersion] = React.useState(0);

    const api = useBackendApi();
    const { libraryId, paths } = useLibrary();
    const navigate = useNavigate();
    const { confirmDelete } = useBookActions();
    const refreshMetadata = useRefreshMetadata();
    const { message } = App.useApp();
    const isAdmin = useIsBooksAdmin();
    const [rowRef, coverAbove] = useWidth(isCoverAbove);
    const isMobile = useIsMobile();

    React.useEffect(() => {
        let active = true;
        setError(null);
        api
            .books()
            .getMetadata(id)
            .then(res => {
                if (active) {
                    setData(res.data);
                }
            })
            .catch(err => {
                if (active) {
                    setError(err.response?.data?.detail ?? err.message ?? 'The request failed.');
                }
            });
        return () => {
            active = false;
        };
    }, [api, id, version]);

    const reload = () => setVersion(v => v + 1);

    const metadata = data?.book_metadata ?? {};
    const title = metadata.title || null;
    useNewCovers(metadata.cover && metadata.cover_url === null ? [id] : [], reload);
    useActivityChange(`books.metadata.${libraryId}`, reload, true);

    const fileProblem = FILE_PROBLEMS[data?.file_status] ?? null;
    const unreadable = fileProblem !== null;

    const refresh = () => refreshMetadata(
        `“${title ?? data.url}”`,
        { books: [id] },
        // The drawer covers the panel
        () => message.info("The refresh is queued: the activity panel in the header shows it."),
    );

    // On a phone only "Read" keeps its text: with the icons alone they stay on one row, large enough for a finger
    const size = isMobile ? "middle" : "small";
    const labelled = label => (isMobile ? { "aria-label": label, title: label } : { children: label });
    const actions = data ? <>
        <Button size={size} type="primary" icon={<ReadOutlined/>} disabled={unreadable} onClick={() => navigate(paths.book(id))}>
            Read
        </Button>
        <Button
            size={size}
            icon={<DownloadOutlined/>}
            disabled={unreadable}
            href={api.books().epubUrl(id)}
            target="_blank"
            {...labelled("Download")}
        />
        {isAdmin && <>
            <Button
                size={size}
                icon={<EditOutlined/>}
                disabled={unreadable}
                onClick={() => navigate(paths.bookEdit(id))}
                {...labelled("Edit EPUB")}
            />
            <Button
                size={size}
                icon={<RedoOutlined/>}
                disabled={unreadable}
                onClick={refresh}
                {...labelled("Refresh metadata")}
            />
            <Button
                size={size}
                danger
                icon={<DeleteOutlined/>}
                onClick={() => confirmDelete(id, title, onClose, fileProblem?.deleteWarning)}
                {...labelled("Delete")}
            />
        </>}
    </> : null;

    const bookItems = [
        { key: 'authors', label: 'Authors', children: valueOrDash(metadata.creator) },
        ...(metadata.series ? [{
            key: 'series',
            label: 'Series',
            children: seriesLabel(metadata.series, metadata.series_index),
        }] : []),
        ...peopleItems(metadata.creators),
        { key: 'publisher', label: 'Publisher', children: valueOrDash(metadata.publisher) },
        { key: 'language', label: 'Language', children: valueOrDash(metadata.language) },
        {
            key: 'publication',
            label: 'Publication date',
            // A day ("2021-03-25"): parsed as a local date, so no time zone moves it
            children: valueOrDash(metadata.publication ? dayjs(metadata.publication).format('D MMM YYYY') : null),
        },
        {
            key: 'modified',
            label: 'Modified date',
            children: valueOrDash(metadata.modified ? dayjs(metadata.modified).format('D MMM YYYY HH:mm') : null),
        },
    ];

    const fileItems = [
        { key: 'path', label: 'Path', children: <CopyableValue value={data?.url}/> },
        { key: 'identifier', label: 'Identifier', children: <CopyableValue value={metadata.identifier}/> },
        { key: 'rights', label: 'Copyright', children: valueOrDash(metadata.rights) },
    ];

    return <DetailLayout
        icon={<BookOutlined/>}
        title={title ?? 'About this book'}
        tags={fileProblem && <Tag color={fileProblem.color} style={{ marginInlineEnd: 0 }}>{fileProblem.tag}</Tag>}
        actions={actions}
        loading={!data && !error}
        // Only when nothing was loaded: a failed reload (after a refresh) keeps the detail, with the error above it
        error={data ? null : error}
    >
        {data && error && <Alert
            type="warning"
            showIcon
            title="The details could not be loaded again: they may be out of date"
            description={error}
            style={{ marginBottom: 16 }}
        />}
        {fileProblem && <Alert
            type={fileProblem.color}
            showIcon
            title={fileProblem.tag}
            description={isAdmin ? `${fileProblem.text} ${fileProblem.adminText}` : fileProblem.text}
            action={<Button size="small" onClick={reload}>Check again</Button>}
            style={{ marginBottom: 16 }}
        />}
        <Row ref={rowRef} gutter={[24, 16]}>
            <Col span={coverAbove ? 12 : 8} offset={coverAbove ? 6 : 0}>
                <BookDetailCover
                    coverUrl={metadata.cover ? metadata.cover_url : null}
                    fullUrl={api.books().coverUrl(id)}
                />
            </Col>
            <Col span={coverAbove ? 24 : 16}>
                <DetailDescriptions items={bookItems} column={1}/>
            </Col>
        </Row>
        <DetailSection title="File">
            <DetailDescriptions items={fileItems} column={1}/>
        </DetailSection>
    </DetailLayout>;
}
