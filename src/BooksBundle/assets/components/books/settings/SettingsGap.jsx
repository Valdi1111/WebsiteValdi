import { useBookSettings } from "@BooksBundle/components/books/BookSettingsContext";
import { useBook } from "@BooksBundle/components/books/BookContext";
import { GAP } from "@BooksBundle/components/books/BookConstants";
import { Flex, InputNumber, Typography } from "antd";
import React from "react";

export default function SettingsGap() {
    const { settings, setSetting } = useBookSettings();
    const { pageLayout } = useBook();

    return (
        <Flex justify="space-between" align="center">
            {/* With one column it is what is left on its sides, when the window is no wider than the text */}
            <Typography.Text>{pageLayout?.columns === 1 ? 'Side margins' : 'Column gap'}</Typography.Text>
            <InputNumber
                style={{ width: 160 }}
                onChange={val => setSetting(GAP, val)}
                value={settings[GAP]}
                formatter={value => `${value}%`}
                parser={value => value.replace('%', '')}
                step={1}
                min={0}
                max={25}
            />
        </Flex>
    );
}
