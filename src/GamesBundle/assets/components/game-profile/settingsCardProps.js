/** What does something of its own in a card, and does not open the settings */
const OWN_ACTION = "a, button, .ant-card-actions";

/**
 * Props of a Card about a game profile, which opens the settings of the profile with a click, or with Enter.
 *
 * @param {Object} profile
 * @param {() => void} onOpenSettings
 */
export default function settingsCardProps(profile, onOpenSettings) {
    return {
        hoverable: true,
        tabIndex: 0,
        role: "group",
        "aria-label": `${profile.nickname || profile.game_uid}, ${profile.game_name}: press Enter for the settings`,
        onClick: ({ target, currentTarget }) => {
            // The clicks inside a tooltip or a popover of the card arrive here too
            if (currentTarget.contains(target) && !target.closest(OWN_ACTION)) {
                onOpenSettings();
            }
        },
        onKeyDown: ({ key, target, currentTarget }) => {
            if (key === "Enter" && target === currentTarget) {
                onOpenSettings();
            }
        },
    };
}
