/**
 * What is lost today when the player does not act. The other sections that ask for attention (weeklies, endgames...)
 * last for days: their card marks them, but they do not make it stand out.
 */
const URGENT_SECTIONS = ["stamina", "dailies", "check_in"];

export function isUrgent(section) {
    return section.attention && URGENT_SECTIONS.includes(section.key);
}

/**
 * Whether the card cannot tell what it is there for: nothing could be read, or one of the sections above could not.
 *
 * @param {import("./useDashboard").DashboardStatus} [status]
 * @returns {boolean}
 */
export function isUnavailable(status) {
    const { error = null, data = null } = status ?? {};
    if (!data) {
        return error !== null;
    }

    return data.error !== null || data.sections.some(({ key, available }) => !available && URGENT_SECTIONS.includes(key));
}

/**
 * How much a profile needs the user: "error" when its data or its login do not work, "warning" when something is
 * urgent, else null.
 *
 * @param {import("./useDashboard").DashboardStatus} [status]
 * @returns {"error"|"warning"|null}
 */
export function attentionLevel(status) {
    const { data = null } = status ?? {};
    if (data?.account.problem || isUnavailable(status)) {
        return "error";
    }

    return data?.account.warning || data?.sections.some(isUrgent) ? "warning" : null;
}
