import { useBook } from "@BooksBundle/components/books/BookContext";
import { CloseOutlined, RollbackOutlined } from "@ant-design/icons";
import { Button, Space } from "antd";
import React from "react";

/**
 * "Back to page N", above the footer after a jump with the slider or to a page: the way back to where the reader was,
 * since the new position is saved by itself. It goes away once used, dismissed, or after a few page turns.
 */
export default function BookJumpBack() {
    const { jumpOrigin, jumpBack, dismissJumpBack } = useBook();

    if (!jumpOrigin) {
        return null;
    }

    return <div id="book-jump-back">
        <Space.Compact>
            <Button size="small" icon={<RollbackOutlined/>} onClick={jumpBack}>Back to page {jumpOrigin.page}</Button>
            <Button size="small" icon={<CloseOutlined/>} onClick={dismissJumpBack} aria-label="Dismiss"/>
        </Space.Compact>
    </div>;
}
