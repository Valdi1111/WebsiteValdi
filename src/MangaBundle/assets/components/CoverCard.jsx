import ItemCover from "@BooksBundle/components/library/item/ItemCover";
import { CheckOutlined, DeleteOutlined, MoreOutlined } from "@ant-design/icons";
import { Button, Checkbox, Dropdown, theme as antdTheme, Typography } from "antd";
import { Link } from "react-router";
import React from "react";
// The cards look and behave like the ones of the books
import "@BooksBundle/components/library/item/BookCard.css";

const READ_STYLE = {
    position: 'absolute',
    top: 6,
    right: 6,
    width: 22,
    height: 22,
    borderRadius: '50%',
    display: 'flex',
    alignItems: 'center',
    justifyContent: 'center',
    fontSize: 12,
    color: '#fff',
    boxShadow: '0 0 0 2px rgba(0, 0, 0, 0.35)',
};

/** Over the cover of what is gone from the disk */
const MISSING_STYLE = {
    position: 'absolute',
    inset: 0,
    display: 'flex',
    alignItems: 'center',
    justifyContent: 'center',
    fontSize: 36,
    color: '#fff',
    background: 'rgba(140, 0, 0, 0.55)',
};

/**
 * A series, a volume or a chapter in a grid (CardGrid): the cover, which is a link, with a bar for the progress or a
 * check once it is read; the title and one line under it.
 *
 * With `onSelect` it can be selected as a book can (see BookCard): a checkbox on the cover, and the whole card while
 * the page is selecting.
 *
 * @param {Object} props
 * @param {?string} props.to address the cover leads to, null without one
 * @param {?string} props.coverUrl
 * @param {string} props.title
 * @param {React.ReactNode} props.subtitle
 * @param {string} [props.hint] the whole name, on hover
 * @param {number} props.fraction how much is read, from 0 to 1
 * @param {boolean} props.read
 * @param {boolean} [props.missing] gone from the disk: a bin on the cover, over a red tint
 * @param {React.ReactNode} [props.icon] the sign shown on the cover on hover
 * @param {Object[]} [props.menu] items of the "More actions" menu
 * @param {React.ReactNode} [props.children] under the title
 * @param {boolean} [props.selecting]
 * @param {boolean} [props.selected]
 * @param {(range: boolean) => void} [props.onSelect] `range`: up to this one (shift+click)
 */
export default function CoverCard({
    to, coverUrl, title, subtitle, hint = title, fraction, read, missing = false, icon, menu, children, selecting = false, selected = false, onSelect,
}) {
    const { token } = antdTheme.useToken();
    const [menuOpen, setMenuOpen] = React.useState(false);

    // While selecting, a click anywhere on the card is for the selection (the checkbox answers by itself)
    const selectInstead = event => {
        if (!event.target.closest('.books-card-select')) {
            event.preventDefault();
            event.stopPropagation();
            onSelect(event.shiftKey);
        }
    };

    const menuButton = className => menu && <Dropdown menu={{ items: menu }} trigger={['click']} destroyOnHidden onOpenChange={setMenuOpen}>
        <Button className={className} type="text" size="small" icon={<MoreOutlined/>} aria-label="More actions"/>
    </Dropdown>;

    const cover = <>
        <ItemCover coverUrl={coverUrl} title={title}/>
        {missing && <span title="Not on the disk" style={MISSING_STYLE}><DeleteOutlined/></span>}
    </>;

    return <div
        className={['books-card', selecting && 'is-selecting', selected && 'is-selected'].filter(Boolean).join(' ')}
        style={{ '--books-card-selected': token.colorPrimary }}
        onClickCapture={selecting ? selectInstead : undefined}
    >
        {onSelect && <Checkbox
            className="books-card-select"
            checked={selected}
            onChange={event => onSelect(event.nativeEvent.shiftKey)}
            aria-label={`Select ${title}`}
        />}
        <div className={`books-card-cover${menuOpen ? ' is-menu-open' : ''}`} style={{ background: token.colorFillQuaternary }}>
            {/* The title is the link for the keyboard */}
            {to ? <Link to={to} aria-hidden="true" tabIndex={-1}>{cover}</Link> : cover}
            {read && <span title="Read" style={{ ...READ_STYLE, background: token.colorSuccess }}><CheckOutlined/></span>}
            {!read && fraction > 0 && <div style={{ position: 'absolute', left: 0, right: 0, bottom: 0, height: 4, background: 'rgba(0, 0, 0, 0.55)' }}>
                <div style={{ width: `${Math.max(fraction * 100, 2)}%`, height: '100%', background: token.colorPrimary }}/>
            </div>}
            <div className="books-card-overlay">
                {icon && <span className="books-card-overlay-read" aria-hidden="true">{icon}</span>}
                {menuButton('books-card-overlay-button is-end')}
            </div>
        </div>
        <div className="books-card-meta">
            <div className="books-card-text">
                <Typography.Text className="books-card-title" title={hint}>
                    {to ? <Link to={to} style={{ color: 'inherit' }}>{title}</Link> : title}
                </Typography.Text>
                <Typography.Text className="books-card-subtitle" type="secondary">{subtitle}</Typography.Text>
            </div>
            {menuButton('books-card-menu-touch')}
        </div>
        {children}
    </div>;
}
