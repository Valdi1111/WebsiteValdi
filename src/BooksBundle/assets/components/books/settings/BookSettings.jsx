import SettingsFont from "@BooksBundle/components/books/settings/SettingsFont";
import SettingsFontSize from "@BooksBundle/components/books/settings/SettingsFontSize";
import SettingsForceFont from "@BooksBundle/components/books/settings/SettingsForceFont";
import SettingsForceFontSize from "@BooksBundle/components/books/settings/SettingsForceFontSize";
import SettingsFullJustification from "@BooksBundle/components/books/settings/SettingsFullJustification";
import SettingsBionicReading from "@BooksBundle/components/books/settings/SettingsBionicReading";
import SettingsSpacing from "@BooksBundle/components/books/settings/SettingsSpacing";
import SettingsGap from "@BooksBundle/components/books/settings/SettingsGap.jsx";
import SettingsWidth from "@BooksBundle/components/books/settings/SettingsWidth";
import SettingsLayout from "@BooksBundle/components/books/settings/SettingsLayout";
import { useBook } from "@BooksBundle/components/books/BookContext";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { SettingOutlined } from "@ant-design/icons";
import { Button, Divider, Drawer, Flex, Typography } from "antd";
import React from "react";
import SettingsForceTextColor from "@BooksBundle/components/books/settings/SettingsForceTextColor.jsx";

export default function BookSettings() {
    const { settingsDrawerOpen, setSettingsDrawerOpen, pageLayout } = useBook();
    const isMobile = useIsMobile();

    return (
        <>
            <Button
                style={{ flexShrink: 0 }}
                color="default"
                variant="filled"
                icon={<SettingOutlined />}
                onClick={() => setSettingsDrawerOpen(current => !current)}
            />
            <Drawer
                title="Settings"
                placement="right"
                size={isMobile ? "100%" : undefined}
                closable={{ placement: 'end' }}
                onClose={() => setSettingsDrawerOpen(false)}
                open={settingsDrawerOpen}
                key="book-settings-drawer"
            >
                <Flex vertical gap="middle">
                    <Divider titlePlacement="start" style={{ margin: 0 }}>Typography / Text</Divider>
                    <SettingsFont />
                    <SettingsFontSize />
                    <SettingsForceFont />
                    <SettingsForceFontSize />
                    <SettingsForceTextColor />
                    <SettingsFullJustification />
                    <SettingsSpacing />
                    {!pageLayout?.fixed && <SettingsBionicReading />}
                    <Divider titlePlacement="start" style={{ margin: 0 }}>Layout / Page Style</Divider>
                    {pageLayout?.fixed ? (
                        <Typography.Text type="secondary">
                            The pages of this book are fixed: it has no columns, widths or reading modes to choose.
                        </Typography.Text>
                    ) : <>
                        <SettingsGap />
                        <SettingsWidth />
                        <Divider titlePlacement="start" style={{ margin: 0 }}>Reading Mode / Pagination</Divider>
                        <SettingsLayout />
                    </>}
                </Flex>
            </Drawer>
        </>
    );
}
