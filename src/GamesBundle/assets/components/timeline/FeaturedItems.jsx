import PullItemImage from "@GamesBundle/components/pulls/PullItemImage";
import { Flex, theme } from "antd";
import React from "react";

/**
 * The items of a banner, with the images of the pulls pages. Nothing for an event, or for a game without these images.
 *
 * @param {import("./timeline").TimelineEntry} entry
 * @param {number} size diameter in px
 * @param {boolean} [preview] whether a click opens the full artwork
 */
export default function FeaturedItems({ entry, size, preview = false }) {
    const { token } = theme.useToken();

    return entry.featured.length > 0 && <Flex component="span" gap={preview ? 8 : 2} wrap={preview} style={{ flexShrink: 0 }}>
        {entry.featured.map(({ name, icon_url: iconUrl, preview_url: previewUrl }) => (
            <PullItemImage
                key={name}
                iconUrl={iconUrl}
                previewUrl={previewUrl}
                name={name}
                size={size}
                preview={preview}
                style={{ background: token.colorFillSecondary, fontSize: Math.round(size * 0.4) }}
            />
        ))}
    </Flex>;
}
