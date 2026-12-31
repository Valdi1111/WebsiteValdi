/** What is lost today when the player does not act. */
const URGENT_SECTIONS = ["stamina", "dailies", "check_in"];

/**
 * What lasts for days is urgent only in the last ones before its end (`ends_at`). The endgames say from when
 * (`urgent_from`), as their reminder is configured. The other sections that ask for attention (expeditions, shop...) are
 * marked on their card, but they do not make it stand out.
 */
const WEEKLIES_URGENT_DAYS = 1;

const DAY = 24 * 60 * 60 * 1000;

export function isUrgent({ key, attention, ends_at: endsAt, urgent_from: urgentFrom }) {
    if (!attention || URGENT_SECTIONS.includes(key)) {
        return attention;
    }
    const now = Date.now();
    // NaN without an end: never urgent
    const end = Date.parse(endsAt);
    const from = key === "weeklies" ? end - WEEKLIES_URGENT_DAYS * DAY : Date.parse(urgentFrom);

    return from <= now && now < end;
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
