import { Flex, theme as antdTheme, Typography } from "antd";
import React from "react";

/**
 * The cover of a book in a card: its thumbnail, or a text cover with the title and the authors when the book has no
 * cover or its thumbnail fails to load. It fills its box (the card gives the 2:3 ratio) and does nothing on click:
 * the card wraps it in the link to the reader.
 *
 * @param {?string} coverUrl the books_thumb thumbnail, null without a cover
 * @param {?string} title
 * @param {?string} creator
 */
export default function ItemCover({ coverUrl, title, creator }) {
    const { token } = antdTheme.useToken();
    const [failed, setFailed] = React.useState(false);

    // Another cover (a list reloaded after Recreate) gets its own chance to load
    React.useEffect(() => setFailed(false), [coverUrl]);

    if (coverUrl && !failed) {
        return <img src={coverUrl} alt={title ?? "Book cover"} loading="lazy" onError={() => setFailed(true)}/>;
    }

    return <Flex
        style={{
            width: '100%',
            height: '100%',
            padding: '12px 0',
            background: token.colorFillTertiary,
        }}
        justify="center"
        align="center"
        vertical
    >
        <div style={{
            borderTop: `${token.lineWidth}px ${token.lineType} ${token.colorBorderSecondary}`,
            borderBottom: `${token.lineWidth}px ${token.lineType} ${token.colorBorderSecondary}`,
            width: '100%',
            padding: 8,
        }}>
            <Typography.Paragraph style={{ marginBottom: 0 }} ellipsis={{ rows: 5 }} strong>
                {title || "Untitled"}
            </Typography.Paragraph>
        </div>
        {creator && <Typography.Text
            style={{ width: '100%', marginTop: 4, padding: '0 8px', fontSize: '90%', textAlign: 'right' }}
            ellipsis
            type="secondary"
        >
            {creator}
        </Typography.Text>}
    </Flex>;
}
