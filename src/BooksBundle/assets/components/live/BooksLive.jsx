import { BOOKS_TOPIC } from "@BooksBundle/components/live/useBookUpdates";
import useIsBooksAdmin from "@BooksBundle/components/useIsBooksAdmin";
import { operationsTopic } from "@CoreBundle/components/activity/activities";
import ActivityProvider from "@CoreBundle/components/activity/ActivityProvider";
import LiveProvider from "@CoreBundle/components/live/LiveProvider";
import React from "react";

const ADMIN_TOPICS = [BOOKS_TOPIC, operationsTopic('books')];

/**
 * The live updates of the books and, for the admins, the operations of the worker: around the layouts, so that the header
 * has them too. The reader and the EPUB editor have none of these layouts, and open no connection.
 */
export default function BooksLive({ children }) {
    const isAdmin = useIsBooksAdmin();

    return <LiveProvider topics={isAdmin ? ADMIN_TOPICS : BOOKS_TOPIC}>
        <ActivityProvider site="books" enabled={isAdmin}>{children}</ActivityProvider>
    </LiveProvider>;
}
