import { useBookSettings } from "@BooksBundle/components/books/BookSettingsContext";
import { BIONIC_READING, BIONIC_STRENGTH, BIONIC_STRENGTHS } from "@BooksBundle/components/books/BookConstants";
import { Checkbox, Flex, Select, Typography } from "antd";
import React from "react";

const options = Object
    .entries(BIONIC_STRENGTHS)
    .map(([id, { name }]) => ({ value: id, label: name }));

export default function SettingsBionicReading() {
    const { settings, setSetting } = useBookSettings();

    return (
        <>
            <Checkbox
                onChange={e => setSetting(BIONIC_READING, e.target.checked)}
                checked={settings[BIONIC_READING]}
            >
                Bionic reading <Typography.Text type="secondary">(the first letters of each word in bold)</Typography.Text>
            </Checkbox>
            {settings[BIONIC_READING] && (
                <Flex justify="space-between" align="center">
                    <Typography.Text>Intensity</Typography.Text>
                    <Select
                        style={{ width: 160 }}
                        onChange={val => setSetting(BIONIC_STRENGTH, val)}
                        value={settings[BIONIC_STRENGTH]}
                        options={options}
                        aria-label="Bionic reading intensity"
                    />
                </Flex>
            )}
        </>
    );
}
