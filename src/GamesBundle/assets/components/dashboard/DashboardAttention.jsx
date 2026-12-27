import { isUnavailable, isUrgent } from "@GamesBundle/components/dashboard/dashboardAttention";
import { Button, Card, Flex, Typography } from "antd";
import React from "react";

/**
 * What asks for the user now, over all the profiles: one line per kind (account, data that could not be read, stamina,
 * dailies, check-in, weeklies and endgames about to end), with a button per profile that goes to its card. Nothing when
 * no profile needs anything.
 *
 * @param {import("./useDashboard").DashboardEntry[]} entries
 * @param {Object<string, import("./useDashboard").DashboardStatus>} statuses
 * @param {(entry: Object) => void} onSelect
 */
export default function DashboardAttention({ entries, statuses, onSelect }) {
    const kinds = new Map();
    const add = (key, label, entry, danger = false) => {
        if (!kinds.has(key)) {
            kinds.set(key, { label, items: [] });
        }
        kinds.get(key).items.push({ entry, danger });
    };

    entries.forEach((entry) => {
        const { account } = statuses[entry.key]?.data ?? {};
        if (account?.problem || account?.warning) {
            add("account", "🔑 Account", entry, Boolean(account.problem));
        }
    });
    entries.forEach((entry) => {
        const status = statuses[entry.key];
        // A lost login already explains why nothing can be read
        if (isUnavailable(status) && !status.data?.account.problem) {
            add("unavailable", "⚠️ Unavailable", entry, true);
        }
    });
    // These two first, then the order in which the first profile shows its sections: the display order of the server
    entries.forEach((entry) => {
        statuses[entry.key]?.data?.sections.filter(isUrgent).forEach((section) => {
            add(section.key, `${section.icon} ${section.label}`, entry);
        });
    });

    if (kinds.size === 0) {
        return null;
    }

    const isOnlyProfileOfGame = ({ profile }) =>
        entries.filter((entry) => entry.profile.game_name === profile.game_name).length === 1;

    return <Card size="small" title="Needs attention">
        <Flex wrap gap="8px 32px">
            {[...kinds].map(([key, { label, items }]) => (
                <Flex key={key} wrap gap={8} align="center">
                    <Typography.Text strong>{label}</Typography.Text>
                    {items.map(({ entry, danger }) => (
                        <Button key={entry.key} size="small" danger={danger} onClick={() => onSelect(entry)}>
                            {isOnlyProfileOfGame(entry)
                                ? entry.profile.game_name
                                : `${entry.profile.game_name} · ${entry.profile.nickname || entry.profile.game_uid}`}
                        </Button>
                    ))}
                </Flex>
            ))}
        </Flex>
    </Card>;
}
