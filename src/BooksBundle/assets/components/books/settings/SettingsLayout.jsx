import { useBookSettings } from "@BooksBundle/components/books/BookSettingsContext";
import { useBook } from "@BooksBundle/components/books/BookContext";
import { LAYOUT, LAYOUTS } from "@BooksBundle/components/books/BookConstants";
import { Flex, Radio, Typography } from "antd";
import React from "react";

const options = Object
    .entries(LAYOUTS)
    .map(([id, { name }]) => ({ value: id, label: name }));

export default function SettingsLayout() {
    const { settings, setSetting } = useBookSettings();
    const { pageLayout } = useBook();

    return (
        <Flex vertical gap="small">
            <Radio.Group
                style={{ width: 160 }}
                // Ant Design Radio.Group provides an event object with target.value
                onChange={e => setSetting(LAYOUT, e.target.value)}
                value={settings[LAYOUT]}
                options={options}
                vertical
            />
            {pageLayout?.fileByFile && (
                <Typography.Text type="secondary">
                    This book has vertical lines: it scrolls sideways, one file at a time.
                </Typography.Text>
            )}
            {pageLayout?.mode === 'double' && pageLayout.columns === 1 && (
                <Typography.Text type="secondary">
                    This window is upright, too narrow for two columns: one is shown.
                </Typography.Text>
            )}
        </Flex>
    );
}
