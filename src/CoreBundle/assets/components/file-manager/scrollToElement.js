// Height of a sticky header over the list: what is under it is not in view
const HEADER_HEIGHT = 56;

/**
 * Brings an element of a long list to the middle of the box that scrolls it, unless it is in view already. Only up and
 * down, and only that box: scrollIntoView() would also move sideways the panels that hide what does not fit in them.
 *
 * @param {HTMLElement} element
 */
export default function scrollToElement(element) {
    let box = element.parentElement;
    while (box && !(box.scrollHeight > box.clientHeight && /(auto|scroll)/.test(getComputedStyle(box).overflowY))) {
        box = box.parentElement;
    }
    if (!box) {
        return;
    }
    const { top, bottom } = element.getBoundingClientRect();
    const view = box.getBoundingClientRect();
    if (top < view.top + HEADER_HEIGHT || bottom > view.bottom) {
        box.scrollTop += (top + bottom) / 2 - (view.top + view.bottom) / 2;
    }
}
