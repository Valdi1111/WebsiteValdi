import { useBookSettings } from "@BooksBundle/components/books/BookSettingsContext";
import { useBook } from "@BooksBundle/components/books/BookContext";
import { WIDTH } from "@BooksBundle/components/books/BookConstants";
import { Flex, InputNumber, Typography } from "antd";
import React from "react";

export default function SettingsWidth() {
    const { settings, setSetting } = useBookSettings();
    const { pageLayout } = useBook();

    return (
        <Flex vertical gap={4}>
            <Flex justify="space-between" align="center">
                <Typography.Text>Width</Typography.Text>
                <InputNumber
                    style={{ width: 160 }}
                    onChange={val => setSetting(WIDTH, val)}
                    value={settings[WIDTH]}
                    formatter={value => `${value}px`}
                    parser={value => value.replace('px', '')}
                    step={50}
                    min={500}
                    max={3000}
                />
            </Flex>
            {pageLayout?.widestLine && (
                <Typography.Text type="secondary">
                    One column stops at {pageLayout.widestLine}px with this font size, to keep the lines readable.
                </Typography.Text>
            )}
        </Flex>
    );
}
