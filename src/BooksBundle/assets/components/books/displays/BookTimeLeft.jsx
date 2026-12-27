import { useBook } from "@BooksBundle/components/books/BookContext";
import { Tooltip, Typography } from "antd";
import React from "react";

/** "12 min", "5 h", "5 h 10 min"; never 0, since something is still on the screen */
function formatMinutes(value) {
    const minutes = Math.max(1, Math.round(value));
    return [[Math.floor(minutes / 60), 'h'], [minutes % 60, 'min']]
        .filter(([count]) => count > 0)
        .map(part => part.join(' '))
        .join(' ');
}

/**
 * "12 min left in chapter": the reading time left, at the pace foliate counts with. The one of the book is next to it
 * when there is room (BookFooter.css), else in the tooltip; it is alone outside the chapters of the contents. Nothing on
 * the last page: the time counts from its start, and its file may be large.
 */
export default function BookTimeLeft() {
    const { timeLeft, location } = useBook();

    if (!timeLeft || location.fraction >= 1) {
        return null;
    }

    const book = `${formatMinutes(timeLeft.book)} left in book`;

    return (
        <Tooltip title={timeLeft.chapter === null ? null : book}>
            <Typography.Text id="book-time-left" type="secondary">
                {timeLeft.chapter === null ? book : <>
                    {formatMinutes(timeLeft.chapter)} left in chapter
                    <span id="book-time-left-total"> · {book}</span>
                </>}
            </Typography.Text>
        </Tooltip>
    );
}
