import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { Flex, Grid, Tag, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * Count tag of a toolbar, as the site's tables show it: the total, or the matches over the total when filtered
 *
 * @param {number} total
 * @param {?number} [filtered] the matches, when a filter or search is active
 * @param {boolean} [compact] short form for phones
 * @param {string} [noun] what is counted ("books")
 */
export function CountTag({ total, filtered = null, compact = false, noun = null }) {
    const style = { marginInlineEnd: 0, fontSize: compact ? 11 : 12 };
    if (filtered !== null && filtered !== total) {
        return <Tag color="cyan" style={style}>
            {compact ? `${filtered}/${total}` : `Filtered: ${filtered.toLocaleString()} / ${total.toLocaleString()}`}
        </Tag>;
    }
    return <Tag color="blue" style={style}>
        {compact || !noun ? total.toLocaleString() : `${total.toLocaleString()} ${noun}`}
    </Tag>;
}

/**
 * Header of the library pages, in the style of the site's table toolbars: the title (with an optional element before
 * it, e.g. a back button), its count and subtitle on the left, the page actions on the right (the admin buttons).
 * Below, on their own row, the controls of the list (search, sort, filters, cover size), which wrap on phones.
 *
 * @param {React.ReactNode} title
 * @param {React.ReactNode} [before] e.g. a back button
 * @param {React.ReactNode} [count] a CountTag
 * @param {React.ReactNode} [tags] other ones after it. On a phone or a tablet they are next to the subtitle, when there is
 *        one, so that the title has more room
 * @param {React.ReactNode} [subtitle]
 * @param {React.ReactNode} [actions]
 * @param {React.ReactNode} [children] the controls
 */
export default function BooksToolbar({ title, before, count, tags, subtitle, actions, children }) {
    const isMobile = useIsMobile();
    const tagsBelow = Grid.useBreakpoint().xl === false && Boolean(subtitle);

    return <Flex vertical gap={isMobile ? 8 : 10} style={{ marginBottom: isMobile ? 8 : 16 }}>
        <Flex align="center" justify="space-between" gap={8}>
            <Flex align="center" gap={8} style={{ minWidth: 0, flex: 1 }}>
                {before}
                <div style={{ minWidth: 0 }}>
                    <Flex align="center" gap={8} style={{ minWidth: 0 }}>
                        <Text strong ellipsis style={{ fontSize: isMobile ? 16 : 18, lineHeight: 1.3 }}>{title}</Text>
                        {count}
                        {!tagsBelow && tags}
                    </Flex>
                    {subtitle && <Flex align="center" gap={6} style={{ minWidth: 0 }}>
                        {tagsBelow && tags}
                        <Text type="secondary" ellipsis style={{ fontSize: 12 }}>{subtitle}</Text>
                    </Flex>}
                </div>
            </Flex>
            {actions && <Flex gap={8} style={{ flexShrink: 0 }}>{actions}</Flex>}
        </Flex>
        {children && <Flex align="center" gap={8} wrap>{children}</Flex>}
    </Flex>;
}
