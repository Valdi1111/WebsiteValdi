import useIsMobile from "@CoreBundle/components/layout/useIsMobile";

/** Space around the content of a page and between its cards on a phone (px) */
const PHONE_GAP = 8;

/**
 * Space between the cards of a page. On a phone it is always the one PageBody leaves around them, so that the edges and
 * the gaps are the same.
 *
 * @template T
 * @param {T} wide the space on the wider screens
 * @returns {T|number}
 */
export default function usePageGap(wide) {
    return useIsMobile() ? PHONE_GAP : wide;
}
