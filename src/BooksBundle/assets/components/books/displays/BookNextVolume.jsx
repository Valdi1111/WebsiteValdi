import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { useBook } from "@BooksBundle/components/books/BookContext";
import { useLibrary } from "@BooksBundle/components/libraries/LibrariesContext";
import { RightOutlined } from "@ant-design/icons";
import { Button } from "antd";
import React from "react";
import { Link, useParams } from "react-router";

/**
 * "Next: …", above the footer on the last page of the book: opens the next volume of the shelf. Nothing when the server
 * does not find one.
 */
export default function BookNextVolume() {
    const { bookId } = useParams();
    const { location, ready } = useBook();
    const { paths } = useLibrary();
    const api = useBackendApi();
    const [next, setNext] = React.useState(null);
    const atTheEnd = ready && location.fraction === 1;

    React.useEffect(() => {
        if (!atTheEnd || next) {
            return;
        }
        let active = true;
        api.books().getNext(bookId)
            .then(res => active && setNext(res.data))
            // Not worth a message: it was not asked for
            .catch(e => console.error("Could not look for the next volume:", e));
        return () => {
            active = false;
        };
    }, [atTheEnd, next, api, bookId]);

    if (!atTheEnd || !next) {
        return null;
    }

    return <Link id="book-next-volume" to={paths.book(next.id)}>
        <Button type="primary" size="small" icon={<RightOutlined/>} iconPlacement="end" tabIndex={-1}>
            <span className="book-next-volume-title">Next: {next.book_metadata?.title || next.url.split('/').pop()}</span>
        </Button>
    </Link>;
}
