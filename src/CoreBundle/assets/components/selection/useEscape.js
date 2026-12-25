import React from "react";

// What Escape closes by itself: the page leaves the key to it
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
export default function useEscape(callback, enabled) {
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
