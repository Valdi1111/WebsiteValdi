/**
 * Color of a pity badge: green for early, gold for mid, red once the S chance is raised (the soft pity of the banner),
 * or after 78% of the limit when the banner has no soft pity.
 */
export function getPityColor(pity, maxPity = 90, softPity = null) {
    const ratio = pity / maxPity;
    if (ratio <= 0.45) {
        return { border: "#52c41a", bg: "rgba(82, 196, 26, 0.14)", badgeBg: "#389e0d", text: "#52c41a" };
    }
    if (softPity === null ? ratio <= 0.78 : pity < softPity) {
        return { border: "#faad14", bg: "rgba(250, 173, 20, 0.14)", badgeBg: "#d48806", text: "#faad14" };
    }
    return { border: "#ff4d4f", bg: "rgba(255, 77, 79, 0.14)", badgeBg: "#cf1322", text: "#ff4d4f" };
}
