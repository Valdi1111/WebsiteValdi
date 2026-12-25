import { useBookSettings } from "@BooksBundle/components/books/BookSettingsContext";
import { BIONIC_READING } from "@BooksBundle/components/books/BookConstants";
import { Checkbox, Typography } from "antd";
import React from "react";

export default function SettingsBionicReading() {
    const { settings, setSetting } = useBookSettings();

    return (
        <Checkbox
            onChange={e => setSetting(BIONIC_READING, e.target.checked)}
            checked={settings[BIONIC_READING]}
        >
            Bionic reading <Typography.Text type="secondary">(the first letters of each word in bold)</Typography.Text>
        </Checkbox>
    );
}
