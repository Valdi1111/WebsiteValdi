import { ArrowLeftOutlined, CloseOutlined } from "@ant-design/icons";
import { Alert, Button, Descriptions, Divider, Drawer, Grid, Skeleton, Tooltip, Typography, theme } from "antd";
import React from "react";

const { Text } = Typography;
const { useBreakpoint } = Grid;

/**
 * The detail drawer shared by the bundles (the anime details, the book details): the drawer itself, the header and
 * body layout, and the pieces every detail uses (bordered descriptions, one-line copyable values, sections).
 *
 * What a bundle shows in it, and when, stays in the bundle: the drawer only knows whether there is a previous detail
 * to go back to, and how to go back or close.
 */

// Width of the drawer on desktop until it is resized; never wider than the screen
const DEFAULT_WIDTH = 900;

/**
 * Columns of the descriptions grid: 1 on phones, 2 or 3 on desktop
 */
export const DETAIL_COLUMNS = { xs: 1, sm: 1, md: 2, lg: 2, xl: 3, xxl: 3 };

/**
 * @typedef {Object} DetailShellState what DetailLayout needs from the drawer around it
 * @property {boolean} canGoBack whether a previous detail is on the stack of the bundle
 * @property {() => void} back shows the previous detail
 * @property {() => void} close closes the drawer
 */

/** @type {React.Context<?DetailShellState>} */
const DetailShellContext = React.createContext(null);
DetailShellContext.displayName = "DetailShellContext";

/**
 * Back and Close of the drawer around a detail content (see DetailDrawer)
 *
 * @returns {DetailShellState}
 */
export function useDetailShell() {
    const ctx = React.useContext(DetailShellContext);
    if (!ctx) {
        throw new Error("useDetailShell must be used inside <DetailDrawer>");
    }
    return ctx;
}

/**
 * A detail drawer, on the right: about 900px wide on desktop (it can be resized from its edge; the width is kept
 * while the page stays open), the whole width on phones. It has no header of its own: each detail renders
 * DetailLayout, whose header carries Back, the title, the tags, the actions and Close.
 *
 * A bundle renders one for all its details (AnimeBundle: DetailDrawerProvider; BooksBundle: BookDetailProvider) and
 * keeps the stack of the details itself: canGoBack and onBack tell the header whether "Back" is shown and what it
 * does. The drawers opened from a detail (the anime season folder edit and delete) are its siblings, never its
 * children, so that they and their confirmations stack above it in the order they open.
 *
 * Destroyed when hidden: drawers of the same level stack in the order their elements are in the page, and a drawer
 * kept while hidden keeps the place where it first opened. Destroyed, it is added again at each opening, so a detail
 * opened from another drawer (the rows of the anime "Add download") opens above it.
 *
 * @param {boolean} open
 * @param {() => void} onClose closes the drawer (Close, Escape, a click on the mask)
 * @param {?(opened: boolean) => void} afterOpenChange called once the open or close animation has ended
 * @param {boolean} canGoBack whether "Back" is shown
 * @param {?() => void} onBack what "Back" does
 */
export default function DetailDrawer({ open, onClose, afterOpenChange, canGoBack = false, onBack = null, children }) {
    const screens = useBreakpoint();
    const isMobile = !screens.sm;
    // Width dragged by the user (pixels), kept while the drawer is mounted; null until the first resize
    const [width, setWidth] = React.useState(null);

    const shell = React.useMemo(() => ({
        canGoBack: canGoBack && onBack !== null,
        back: onBack ?? (() => {}),
        close: onClose,
    }), [canGoBack, onBack, onClose]);

    return (
        <Drawer
            open={open}
            placement="right"
            size={isMobile ? "100%" : `min(${width ?? DEFAULT_WIDTH}px, 95vw)`}
            resizable={isMobile ? false : { onResize: setWidth }}
            closable={false}
            destroyOnHidden
            onClose={onClose}
            afterOpenChange={afterOpenChange}
            styles={{ body: { padding: 0, display: "flex", flexDirection: "column", overflow: "hidden" } }}
        >
            <DetailShellContext value={shell}>
                {children}
            </DetailShellContext>
        </Drawer>
    );
}

/**
 * Header and body of a detail. The header stays in place while the body scrolls: "Back" (when a previous detail is
 * on the stack), the icon and the title with the state tags, the actions (small buttons with icon and text; beside
 * the title on desktop, under it on small screens) and Close. The body shows a skeleton while loading, the error
 * when the detail could not be loaded at all, otherwise its children.
 *
 * @param {React.ReactNode} title
 * @param {?React.ReactNode} icon shown before the title (the kind of detail)
 * @param {?React.ReactNode} tags state tags, next to the title
 * @param {?React.ReactNode} actions the action buttons (nothing for users who may not run them)
 * @param {boolean} loading the first load is running (nothing to show yet)
 * @param {?string} error why the detail could not be loaded (shown instead of the children)
 */
export function DetailLayout({ title, icon = null, tags = null, actions = null, loading = false, error = null, children }) {
    const { canGoBack, back, close } = useDetailShell();
    const screens = useBreakpoint();
    const isSmall = !screens.md;
    const { token } = theme.useToken();

    const actionsBlock = actions ? (
        <div style={{ display: "flex", flexWrap: "wrap", gap: 8, alignItems: "center" }}>{actions}</div>
    ) : null;

    return (
        <>
            <div
                style={{
                    flex: "none",
                    padding: isSmall ? "12px 12px" : "16px 24px",
                    borderBottom: `${token.lineWidth}px ${token.lineType} ${token.colorSplit}`,
                    display: "flex",
                    flexDirection: "column",
                    gap: 8,
                }}
            >
                <div style={{ display: "flex", alignItems: "flex-start", gap: 8 }}>
                    {canGoBack && (
                        <Tooltip title="Back to the previous detail">
                            <Button size="small" icon={<ArrowLeftOutlined />} onClick={back}>
                                Back
                            </Button>
                        </Tooltip>
                    )}
                    <div style={{ flex: 1, minWidth: 0, display: "flex", flexWrap: "wrap", alignItems: "center", gap: 8 }}>
                        <span
                            style={{
                                fontSize: token.fontSizeLG,
                                fontWeight: token.fontWeightStrong,
                                lineHeight: token.lineHeightLG,
                                minWidth: 0,
                                wordBreak: "break-word",
                            }}
                        >
                            {/* Inside the title, so that a long title wraps under it instead of leaving it alone */}
                            {icon && <span style={{ marginInlineEnd: 8, color: token.colorTextSecondary }}>{icon}</span>}
                            {title}
                        </span>
                        {tags && <div style={{ display: "flex", flexWrap: "wrap", gap: 4, alignItems: "center" }}>{tags}</div>}
                    </div>
                    {!isSmall && actionsBlock}
                    <Button type="text" size="small" icon={<CloseOutlined />} aria-label="Close" onClick={close} />
                </div>
                {isSmall && actionsBlock}
            </div>
            <div style={{ flex: 1, minHeight: 0, overflow: "auto", padding: isSmall ? 12 : 24 }}>
                {loading
                    ? <Skeleton active paragraph={{ rows: 6 }} />
                    : error
                        ? <Alert type="error" showIcon title="The details could not be loaded" description={error} />
                        : children}
            </div>
        </>
    );
}

/**
 * Bordered descriptions of a detail: responsive columns by default (DETAIL_COLUMNS); one column for the long
 * values (paths, URLs, errors), which then get the whole width.
 *
 * The labels stay on one line and as narrow as they are ("width: 1%" on their cells): the table shares its spare
 * width by the content widths, and a OneLine value has none, so without it the labels would take most of the row.
 */
export function DetailDescriptions({ items, column = DETAIL_COLUMNS }) {
    return (
        <Descriptions
            bordered
            size="small"
            column={column}
            items={items}
            styles={{ label: { whiteSpace: "nowrap", width: "1%" } }}
        />
    );
}

/**
 * A titled section of a detail body
 */
export function DetailSection({ title, children }) {
    return (
        <>
            <Divider titlePlacement="start">{title}</Divider>
            {children}
        </>
    );
}

/**
 * Keeps a one-line value inside its descriptions cell: the bordered descriptions are an auto-layout table, where a
 * long unbroken value would widen the table instead of being cut. With no width of its own, the value takes the width
 * the cell gets from the others, and its ellipsis applies.
 */
export function OneLine({ children }) {
    return <div style={{ width: 0, minWidth: "100%" }}>{children}</div>;
}

/**
 * A path or URL on one line, cut with an ellipsis (the full value in the tooltip), with a copy button. "-" (or the
 * placeholder) when there is no value.
 */
export function CopyableValue({ value, placeholder = "-" }) {
    if (value === null || value === undefined || value === "") {
        return <Text type="secondary">{placeholder}</Text>;
    }
    return (
        <OneLine>
            <Text copyable={{ text: value }} ellipsis={{ tooltip: value }}>{value}</Text>
        </OneLine>
    );
}
