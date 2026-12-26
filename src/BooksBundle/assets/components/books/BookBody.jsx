import SpinComponent from "@CoreBundle/components/SpinComponent";
import { Flex, Layout, theme as antdTheme } from "antd";
import React from "react";

/**
 * The page area, filled by BookId.jsx.
 *
 * @param {boolean} loading
 * @param {React.RefObject<HTMLElement>} viewerRef the element foliate's view goes into
 * @param {boolean} ignorePointer lets the pointer events through the book (its iframe would take them)
 */
export default function BookBody({ loading, viewerRef, ignorePointer = false }) {
    const { token: { colorBgElevated, colorTextTertiary } } = antdTheme.useToken();

    return <Layout.Content id="book-body" style={{ height: '100%', background: colorBgElevated }}>
        <Flex
            ref={viewerRef}
            id="book-view"
            style={{
                height: '100%',
                pointerEvents: ignorePointer ? 'none' : undefined,
                // Inherited by whatever scrolls the book, inside foliate's shadow root too: the browser's own scrollbar
                // is white in the dark theme. Not color-scheme, which would give the pages a white background
                scrollbarColor: `${colorTextTertiary} transparent`,
            }}
            justify="center"
        />
        <SpinComponent loading={loading} size="large"/>
    </Layout.Content>;
}
