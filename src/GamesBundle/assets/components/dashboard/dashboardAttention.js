/** What is lost today when the player does not act. */
const URGENT_SECTIONS = ["stamina", "dailies", "check_in"];

/**
 * What lasts for days is urgent only in the last ones: how many before its end (`ends_at`). The other sections that
 * ask for attention (expeditions, shop...) are marked on their card, but they do not make it stand out.
 */
const URGENT_DAYS_BEFORE_END = { weeklies: 1, endgames: 3 };

const DAY = 24 * 60 * 60 * 1000;

export function isUrgent({ key, attention, ends_at: endsAt }) {
    if (!attention || URGENT_SECTIONS.includes(key)) {
        return attention;
    }
    // NaN without an end: never urgent
    const timeLeft = Date.parse(endsAt) - Date.now();

    return timeLeft > 0 && timeLeft <= URGENT_DAYS_BEFORE_END[key] * DAY;
}

/**
 * Whether the card cannot tell what it is there for: nothing could be read, or one of URGENT_SECTIONS could not.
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
