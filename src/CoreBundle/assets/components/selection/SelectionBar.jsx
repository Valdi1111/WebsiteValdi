import { CloseOutlined, DownOutlined } from "@ant-design/icons";
import { Button, Dropdown, Flex, theme as antdTheme, Tooltip, Typography } from "antd";
import React from "react";

const { Text } = Typography;

// What Escape closes by itself: the bar leaves the key to it
const OPEN_POPUPS = [
    '.ant-modal-wrap:not([style*="display: none"])',
    '.ant-drawer-open',
    '.ant-image-preview',
    '.ant-dropdown:not(.ant-dropdown-hidden)',
    '.ant-select-dropdown:not(.ant-select-dropdown-hidden)',
    '.ant-popover:not(.ant-popover-hidden)',
].join(', ');

/**
 * Runs `callback` on Escape, unless the key is for something else: a field being typed in, or an open menu, drawer or
 * dialog
 *
 * @param {() => void} callback
 * @param {boolean} enabled
 */
function useEscape(callback, enabled) {
    const latest = React.useRef(callback);
    latest.current = callback;
    React.useEffect(() => {
        if (!enabled) {
            return undefined;
        }
        const onKeyDown = event => {
            const typing = event.target.closest?.('input:not([type="checkbox"]), textarea, [contenteditable="true"]');
            if (event.key === 'Escape' && !event.isComposing && !typing && !document.querySelector(OPEN_POPUPS)) {
                latest.current();
            }
        };
        // Before the popups hear it: they are still open here when the key is for them
        window.addEventListener('keydown', onKeyDown, true);
        return () => window.removeEventListener('keydown', onKeyDown, true);
    }, [enabled]);
}

/**
 * @typedef {Object} BarAction
 * @property {string} key
 * @property {string} label
 * @property {React.ReactNode} icon
 * @property {() => void} onClick
 * @property {boolean} [danger]
 * @property {boolean} [primary]
 * @property {?string} [disabledReason] why it cannot be used now: the action is disabled and says so
 */

/**
 * The bar of a selection: how many items are selected, "Select all" (or "Clear" once they all are), the actions on
 * them, and a cross that leaves the selection, as Escape does. It fills the width of what is around it, on one line even
 * on a phone, where the actions are in one menu.
 *
 * It only shows what it is given: useSelection holds the selection, useBulkAction runs the actions. The file manager
 * also uses it for the files waiting to be pasted.
 *
 * Put it before the list in the page (and move it below with CSS, `order`, where it should show at the bottom), so that
 * the keyboard reaches it without going through every item.
 *
 * @param {string} label "12 selected"
 * @param {React.ReactNode} [note] a smaller line under it
 * @param {BarAction[]} actions
 * @param {() => void} [onSelectAll] no button without it
 * @param {string} [selectAllLabel]
 * @param {boolean} [allSelected] shows "Clear" instead
 * @param {() => void} [onClear]
 * @param {() => void} onCancel
 * @param {string} [cancelLabel]
 * @param {boolean} [cancelOnEscape]
 * @param {boolean} [compact] always one line, with one menu for the actions when they are several (a phone)
 * @param {boolean} [disabled] nothing can be done now (the list is loading)
 * @param {boolean} [autoFocus] takes the focus when it appears: for a mode begun from a button, not from an item
 * @param {string} [ariaLabel]
 * @param {Object} [style]
 */
export default function SelectionBar({
    label,
    note = null,
    actions,
    onSelectAll,
    selectAllLabel = "Select all",
    allSelected = false,
    onClear,
    onCancel,
    cancelLabel = "Leave the selection",
    cancelOnEscape = true,
    compact = false,
    disabled = false,
    autoFocus = false,
    ariaLabel = "Selection",
    style,
}) {
    const { token } = antdTheme.useToken();
    const bar = React.useRef(null);
    useEscape(onCancel, cancelOnEscape);

    React.useEffect(() => {
        if (autoFocus) {
            bar.current?.focus({ preventScroll: true });
        }
        // Only when it appears
    }, []);

    let buttons;
    if (compact && actions.length > 1) {
        buttons = <Dropdown
            trigger={['click']}
            placement="topRight"
            disabled={disabled}
            menu={{
                items: actions.map(({ key, label: text, icon, danger, onClick, disabledReason }) => ({
                    key,
                    icon,
                    danger,
                    onClick,
                    disabled: Boolean(disabledReason),
                    // No tooltip on a phone: the reason is part of the entry
                    label: disabledReason ? <>
                        {text}
                        <div style={{ fontSize: 12, whiteSpace: 'normal', maxWidth: 240 }}>{disabledReason}</div>
                    </> : text,
                })),
            }}
        >
            <Button type="primary" icon={<DownOutlined/>} iconPlacement="end">Actions</Button>
        </Dropdown>;
    } else {
        buttons = actions.map(({ key, label: text, icon, danger, primary, onClick, disabledReason }) => <Tooltip
            key={key}
            title={disabledReason}
        >
            <Button
                icon={icon}
                danger={danger}
                type={primary ? 'primary' : 'default'}
                disabled={disabled || Boolean(disabledReason)}
                onClick={onClick}
            >
                {text}
            </Button>
        </Tooltip>);
    }

    return <Flex
        ref={bar}
        role="group"
        aria-label={ariaLabel}
        tabIndex={-1}
        align="center"
        gap={8}
        wrap={!compact}
        style={{
            padding: '6px 8px',
            background: token.colorPrimaryBg,
            border: `${token.lineWidth}px ${token.lineType} ${token.colorPrimaryBorder}`,
            borderRadius: token.borderRadius,
            outline: 'none',
            ...style,
        }}
    >
        <Button type="text" icon={<CloseOutlined/>} onClick={onCancel} aria-label={cancelLabel} title={cancelLabel}/>
        {/* A long note (file names) is cut, it does not push the buttons to another line */}
        <div style={{ minWidth: 0, maxWidth: compact ? undefined : 360, flex: compact ? '1 1 0' : '0 1 auto', lineHeight: 1.3 }}>
            <Text strong ellipsis role="status" style={{ display: 'block' }}>{label}</Text>
            {note && <Text type="secondary" ellipsis style={{ display: 'block', fontSize: 12 }}>{note}</Text>}
        </div>
        {onSelectAll && <Button
            type="text"
            size="small"
            disabled={disabled}
            onClick={allSelected ? onClear : onSelectAll}
            style={{ flexShrink: 0 }}
        >
            {allSelected ? "Clear" : selectAllLabel}
        </Button>}
        <Flex gap={8} wrap={!compact} style={{ marginInlineStart: 'auto', flexShrink: compact ? 0 : 1 }}>{buttons}</Flex>
    </Flex>;
}
