/**
 * What the keys, the wheel and the fingers ask for, apart from what the reader does about it. Directions are 1 (forward
 * in the text) and -1.
 */

/** Elements that use the keys themselves */
const TYPING = 'input:not([type="button"]), textarea, select, [contenteditable=""], [contenteditable="true"]';
/** What is open over the book */
const OVERLAYS = '.ant-drawer, .ant-modal, .ant-popover, .ant-dropdown, .ant-select-dropdown, [role="dialog"], [role="menu"]';
/** Elements the space bar presses */
const PRESSED_BY_SPACE = 'button, summary, [role="button"], [role="checkbox"], [role="radio"], [role="tab"]';
/** Elements of a book that do something by themselves when tapped */
const TAPPED = 'a[href], button, input, select, textarea, label, summary, audio, video';

const KEYS = {
    ArrowLeft: 'left',
    ArrowRight: 'right',
    ArrowUp: 'up',
    ArrowDown: 'down',
    PageUp: 'previous',
    PageDown: 'next',
    Home: 'start',
    End: 'end',
};

/**
 * @param {KeyboardEvent} event in the page or in a section of the book
 * @returns {?string} left, right, up, down, previous, next, start or end; null when the key is not for the book
 */
export function keyAction(event) {
    const { key, target } = event;
    if (event.defaultPrevented || event.ctrlKey || event.metaKey || event.altKey) {
        return null;
    }
    if (target?.closest?.(TYPING) || target?.closest?.(OVERLAYS)) {
        return null;
    }
    if (key === ' ') {
        return target?.closest?.(PRESSED_BY_SPACE) ? null : event.shiftKey ? 'previous' : 'next';
    }
    // With Shift they select text
    return event.shiftKey ? null : KEYS[key] ?? null;
}

/** Milliseconds without events after which a movement of the wheel is over; the inertia of a trackpad has no such gap */
const PAUSE = 150;
/** Pixels a trackpad must move before the page turns: less is a finger laid on it */
const LEAST_MOVEMENT = 30;
/** The first moments of a movement, while it only gets faster */
const START = 300;
/** Pixels past the end of a file, in the continuous scroll, to go on to the next one: three quick notches */
const PUSH = 300;

const pixels = ({ deltaY, deltaMode }) => Math.abs(deltaY) * (deltaMode === 1 ? 33 : deltaMode === 2 ? 800 : 1);

/** A click of a mouse wheel: whole steps of 120, where a trackpad starts with a few pixels */
const isNotch = event => event.deltaMode !== 0
    || (Math.abs(event.deltaY) >= 50 && event.wheelDeltaY !== 0 && event.wheelDeltaY % 120 === 0);

/**
 * Turns the events of the wheel into page turns: one for each notch of a mouse wheel, one for each movement on a
 * trackpad, whose inertia keeps sending events for a second after the fingers have left it.
 *
 * In the continuous scroll the browser scrolls by itself, up to the end of the file. A movement that starts there, and
 * is long enough not to be an accident, goes on to the next file.
 */
export class WheelGestures {
    #last = -Infinity;
    #direction = 0;
    #started = 0;
    #speed = 0;
    #moved = 0;
    #turned = false;
    #trackpad = false;
    #fromEdge = false;

    /**
     * @param {(direction: number) => void} turn
     * @param {(direction: number) => boolean} atEdge in the continuous scroll, see isAtEdge()
     */
    constructor(turn, atEdge) {
        this.turn = turn;
        this.atEdge = atEdge;
    }

    /**
     * @param {WheelEvent} event
     * @param {boolean} scrolled the continuous scroll
     * @param {number} now milliseconds: the time of the event has another origin in each section
     */
    handle(event, scrolled, now = performance.now()) {
        // With Ctrl it is the zoom of the browser, also for two fingers on a trackpad
        if (event.ctrlKey || event.deltaY === 0 || Math.abs(event.deltaX) > Math.abs(event.deltaY)) {
            return;
        }
        const size = pixels(event);
        const direction = Math.sign(event.deltaY);
        const paused = now - this.#last > PAUSE;
        const notch = isNotch(event) && (paused || !this.#trackpad);
        if (paused || direction !== this.#direction
            // Pushed again before the inertia was over
            || (!notch && now - this.#started > START && size > this.#speed * 1.6 + 8)) {
            this.#started = now;
            this.#speed = size;
            this.#moved = 0;
            this.#turned = false;
            this.#trackpad = !notch;
            this.#fromEdge = scrolled && this.atEdge(direction);
        }
        this.#last = now;
        this.#direction = direction;
        this.#speed += (size - this.#speed) * 0.3;
        this.#moved += size;

        if (scrolled && this.#turned) {
            // The rest of the movement that went on to this file must not scroll it
            event.preventDefault();
        } else if (notch && !scrolled) {
            this.turn(direction);
        } else if (!this.#turned && (scrolled ? this.#fromEdge && this.#moved >= PUSH : this.#moved >= LEAST_MOVEMENT)) {
            this.#turned = true;
            this.turn(direction);
        }
    }
}

/** A finger that moves more than this, in pixels, or stays longer than this, in milliseconds, is not a tap */
const TAP = { distance: 10, time: 400 };
/** The click of a tap comes right after it; the one of a mouse has no tap before */
const CLICK_DELAY = 700;

/**
 * @typedef {object} Touch
 * @property {number} dx pixels to the right
 * @property {number} dy pixels down
 * @property {boolean} still it has hardly moved: a tap, or a long press
 */

/**
 * The gestures of a single finger on a section of the book, or on the margins around it.
 *
 * @param {Document|HTMLElement} target
 * @param {object} reader
 * @param {() => boolean} reader.onStart whether the touch is for something else (a selection to dismiss)
 * @param {(touch: Touch) => void} reader.onEnd the end of a touch, or of the last finger of several (then not moved)
 * @param {(x: number, mouse: boolean) => boolean} reader.takesTap whether a tap there, or a click of a mouse, is for the
 *     reader; x is from 0 (the left side of the window) to 1
 * @param {(x: number) => void} reader.onTap a tap the reader takes, that nothing in the book has answered to
 * @returns {() => void} stops listening
 */
export function listenToTouches(target, { onStart, onEnd, takesTap, onTap }) {
    let start = null;
    let tappedAt = -Infinity;

    const listeners = {
        touchstart: event => {
            const [{ screenX: x, screenY: y }] = event.changedTouches;
            const busy = onStart();
            start = { x, y, time: performance.now(), alone: event.touches.length === 1, busy };
        },
        touchend: event => {
            if (event.touches.length > 0 || !start) {
                return;
            }
            const [{ screenX, screenY }] = event.changedTouches;
            const { x, y, time, alone, busy } = start;
            start = null;
            const [dx, dy] = alone ? [screenX - x, screenY - y] : [0, 0];
            const touch = { dx, dy, still: alone && Math.hypot(dx, dy) < TAP.distance };
            const now = performance.now();
            if (touch.still && !busy && now - time < TAP.time) {
                tappedAt = now;
            }
            onEnd(touch);
        },
        // The browser has taken the touch over, for a selection or the zoom
        touchcancel: () => {
            start = null;
            onEnd({ dx: 0, dy: 0, still: false });
        },
        click: event => {
            const tapped = performance.now() - tappedAt < CLICK_DELAY;
            tappedAt = -Infinity;
            // Not the click at the end of a selection
            const mouse = !tapped && event.pointerType === 'mouse' && (event.view.getSelection()?.isCollapsed ?? true);
            if ((!tapped && !mouse) || event.target?.closest?.(TAPPED)) {
                return;
            }
            const frame = event.view?.frameElement;
            const { left, width } = frame?.getBoundingClientRect() ?? { left: 0, width: window.innerWidth };
            const x = (left + event.clientX * width / event.view.innerWidth) / window.innerWidth;
            // The listeners of the book come before this one, and mark what they answer to
            if (event.defaultPrevented || !takesTap(x, mouse)) {
                return;
            }
            // Or Chrome on Android selects the word under the finger and looks it up (Touch to Search): it does so with
            // every tap on a text that the page does not say it has handled
            event.preventDefault();
            // After foliate's listener, which says whether the tap was on a note
            setTimeout(() => onTap(x));
        },
    };
    for (const [type, listener] of Object.entries(listeners)) {
        // The browser scrolls without waiting for the touches; a click is marked as handled
        target.addEventListener(type, listener, { passive: type !== 'click' });
    }
    return () => Object.entries(listeners).forEach(([type, listener]) => target.removeEventListener(type, listener));
}
