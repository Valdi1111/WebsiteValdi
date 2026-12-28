import ItemCover from "@BooksBundle/components/library/item/ItemCover";
import { ReadOutlined } from "@ant-design/icons";
import { theme as antdTheme, Typography } from "antd";
import { Link } from "react-router";
import React from "react";
import "./BookCard.css";

/** Two lines at most: on a phone a card is too narrow for "Chapter 12, page 8 of 40" on one */
const SUBTITLE_STYLE = {
    display: '-webkit-box',
    WebkitBoxOrient: 'vertical',
    WebkitLineClamp: 2,
    overflow: 'hidden',
    whiteSpace: 'normal',
};

/**
 * A card of the home page, with the look of the ones of the libraries (BookCard). The cover and the title lead to two
 * places. The home page of the manga has the same cards.
 *
 * @param {Object} props
 * @param {string} props.coverTo
 * @param {string} props.titleTo
 * @param {boolean} [props.opensReader] the cover does: it says so on hover
 * @param {?string} props.coverUrl
 * @param {?string} props.title
 * @param {?string} [props.creator] for the cover of a book without one
 * @param {?string} props.subtitle
 * @param {number} [props.fraction] how much is read, from 0 to 1
 */
export default function DashboardCard({ coverTo, titleTo, opensReader = false, coverUrl, title, creator, subtitle, fraction = 0 }) {
    const { token } = antdTheme.useToken();
    const name = title || 'Untitled';
    // Two links to the same place: the title is the one for the keyboard
    const hidden = coverTo === titleTo ? { 'aria-hidden': true, tabIndex: -1 } : { 'aria-label': `Read ${name}` };

    return <div className="books-card">
        <div className="books-card-cover" style={{ background: token.colorFillQuaternary }}>
            <Link to={coverTo} {...hidden}>
                <ItemCover coverUrl={coverUrl} title={name} creator={creator}/>
            </Link>
            {fraction > 0 && <div style={{ position: 'absolute', left: 0, right: 0, bottom: 0, height: 4, background: 'rgba(0, 0, 0, 0.55)' }}>
                <div style={{ width: `${Math.max(fraction * 100, 2)}%`, height: '100%', background: token.colorPrimary }}/>
            </div>}
            <div className="books-card-overlay">
                {opensReader && <span className="books-card-overlay-read" aria-hidden="true"><ReadOutlined/></span>}
            </div>
        </div>
        <div className="books-card-meta">
            <div className="books-card-text">
                <Typography.Text className="books-card-title" title={name}>
                    <Link to={titleTo} style={{ color: 'inherit' }}>{name}</Link>
                </Typography.Text>
                {subtitle && <Typography.Text className="books-card-subtitle" type="secondary" title={subtitle}>
                    <span style={SUBTITLE_STYLE}>{subtitle}</span>
                </Typography.Text>}
            </div>
        </div>
    </div>;
}
