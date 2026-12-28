import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { libraryPaths } from "@BooksBundle/components/libraries/libraryPaths";
import DashboardCard from "@BooksBundle/components/library/item/DashboardCard";
import { CardSizeSlider, useCardSize } from "@BooksBundle/components/library/list/useCardSize";
import DashboardPage from "@CoreBundle/components/dashboard/DashboardPage";
import React from "react";

function bookCard(book) {
    const paths = libraryPaths(book.library_id);
    return <DashboardCard
        key={book.id}
        coverTo={paths.book(book.id)}
        titleTo={book.shelf_id === null ? paths.all : paths.shelf(book.shelf_id)}
        opensReader
        coverUrl={book.cover_url}
        title={book.title}
        creator={book.creator}
        subtitle={book.series || book.creator}
        fraction={book.fraction}
    />;
}

/**
 * The home page (`/`): the books the user is reading, then the last ones added to each library.
 */
export default function Home() {
    const api = useBackendApi();
    const [size] = useCardSize();

    return <DashboardPage
        request={api.getDashboard}
        itemWidth={size}
        slider={<CardSizeSlider/>}
        renderContinue={bookCard}
        renderAdded={bookCard}
    />;
}
