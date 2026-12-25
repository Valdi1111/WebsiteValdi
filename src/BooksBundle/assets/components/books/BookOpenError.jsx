import { useLibrary } from "@BooksBundle/components/libraries/LibrariesContext";
import { FileRequestError } from "@BooksBundle/utils/httpRangeReader";
import { Button, Flex, Result, Typography, theme as antdTheme } from "antd";
import React from "react";
import { useNavigate } from "react-router";

/**
 * What the reader says for each reason a book did not open. "missing" and "library_unavailable" are the values of
 * the book's file_status (README §5.2).
 */
const ERRORS = {
    missing: {
        status: 'warning',
        title: "The file of this book is missing",
        text: "It is no longer in the library: it was moved, renamed or deleted. If it goes back to its place, the book opens again where you left it, with its bookmarks and notes.",
    },
    library_unavailable: {
        status: 'warning',
        title: "The library cannot be reached",
        text: "Its folder does not answer: the disk may not be mounted. The book is probably still there, and your position, bookmarks and notes are safe.",
        retry: true,
    },
    not_found: {
        status: '404',
        title: "Book not found",
        text: "It may have been removed from the library.",
    },
    unreadable: {
        status: 'error',
        title: "This book cannot be opened",
        text: "Its file may be damaged, or not be an EPUB the reader understands.",
        detail: true,
    },
    request: {
        status: 'error',
        title: "The book could not be loaded",
        text: "The server did not answer as expected.",
        detail: true,
        retry: true,
    },
};

/**
 * The key of ERRORS for an error thrown while opening the book: by the API (axios), by the reads of the file, or by
 * foliate on a file it cannot open.
 *
 * @param {Error} error
 * @returns {string}
 */
export function openErrorKind(error) {
    if (error instanceof FileRequestError) {
        return { 404: 'missing', 503: 'library_unavailable' }[error.status] ?? 'request';
    }
    if (error.isAxiosError) {
        return error.response?.status === 404 ? 'not_found' : 'request';
    }
    return 'unreadable';
}

/**
 * The page shown instead of the reader when the book did not open: what happened, and the way back to the library.
 *
 * @param {{kind: string, detail?: string, path?: string}} error detail: the message of the error; path: the file in
 *        the library
 * @param {string} title the title of the book, when it is known
 * @param {() => void} onRetry opens the book again
 */
export default function BookOpenError({ error, title, onRetry }) {
    const { token: { colorBgContainer } } = antdTheme.useToken();
    const navigate = useNavigate();
    const { paths } = useLibrary();
    const { status, title: heading, text, detail, retry } = ERRORS[error.kind] ?? ERRORS.request;

    return <Flex justify="center" align="center" style={{ height: '100%', overflow: 'auto', background: colorBgContainer }}>
        <Result
            status={status}
            title={heading}
            subTitle={<Flex vertical gap={8} style={{ maxWidth: 560, margin: '0 auto' }}>
                {title && <Typography.Text strong>{title}</Typography.Text>}
                <span>{text}</span>
                {error.path && <Typography.Text type="secondary" style={{ wordBreak: 'break-word' }}>{error.path}</Typography.Text>}
                {detail && error.detail && <Typography.Text type="secondary" style={{ wordBreak: 'break-word' }}>{error.detail}</Typography.Text>}
            </Flex>}
            extra={<Flex gap={8} justify="center" wrap>
                {retry && <Button type="primary" onClick={onRetry}>Try again</Button>}
                <Button type={retry ? 'default' : 'primary'} onClick={() => navigate(paths.all)}>Back to the library</Button>
            </Flex>}
        />
    </Flex>;
}
