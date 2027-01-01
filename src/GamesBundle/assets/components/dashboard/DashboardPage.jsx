import usePageGap from "@CoreBundle/components/layout/usePageGap";
import PageBody from "@CoreBundle/components/layout/PageBody";
import ProviderContexts from "@GamesBundle/components/ProviderContexts";
import DashboardAttention from "@GamesBundle/components/dashboard/DashboardAttention";
import DashboardCard from "@GamesBundle/components/dashboard/DashboardCard";
import DashboardEndingSoon from "@GamesBundle/components/dashboard/DashboardEndingSoon";
import useDashboard from "@GamesBundle/components/dashboard/useDashboard";
import GameProfileSettingsDrawer from "@GamesBundle/components/game-profile/GameProfileSettingsDrawer";
import GameProfileStatusDrawer from "@GamesBundle/components/game-profile/GameProfileStatusDrawer";
import { ReloadOutlined } from "@ant-design/icons";
import { Alert, Button, Empty, Flex, Grid, Spin, Typography } from "antd";
import React from "react";

// One column on a phone, five at 2500 px
const COLUMNS = "repeat(auto-fill, minmax(min(100%, 440px), 1fr))";

/**
 * First page of the games site: one card per active profile of the user, across the providers, with its live status.
 *
 * @param {{ providers: Array<Object> }} props granted provider descriptors, in tab order
 */
export default function DashboardPage({ providers }) {
    const isMobile = Grid.useBreakpoint().sm === false;
    const gap = usePageGap(16);
    const { entries, statuses, error, loading, load, loadStatus } = useDashboard(providers);
    // The entry is kept on close, so that the header of the drawer does not vanish during the animation
    const [drawer, setDrawer] = React.useState({ name: null, entry: null });
    const closeDrawer = () => setDrawer(({ entry }) => ({ name: null, entry }));
    const cards = React.useRef({});

    return <PageBody><Flex vertical gap={gap}>
        <Flex justify="space-between" align="center" gap="middle">
            <Typography.Title level={isMobile ? 4 : 3} style={{ margin: 0 }}>Dashboard</Typography.Title>
            {/* A page or a card that shows nothing yet has no cached data to skip, and the refreshes are counted */}
            <Button icon={<ReloadOutlined/>} loading={loading} onClick={() => load({ fresh: entries !== null })}>Refresh all</Button>
        </Flex>

        {error && <Alert type="error" showIcon title="The game profiles could not be loaded." description={error}/>}

        {entries === null
            ? !error && <Flex justify="center" style={{ padding: 60 }}><Spin size="large"/></Flex>
            : entries.length === 0
                ? <Empty description="No active game profiles: add an account in the page of its provider"/>
                : <>
                    <DashboardAttention
                        entries={entries}
                        statuses={statuses}
                        onSelect={({ key }) => cards.current[key].scrollIntoView({ behavior: "smooth", block: "center" })}
                    />
                    <DashboardEndingSoon/>
                    <div style={{ display: "grid", gridTemplateColumns: COLUMNS, gap }}>
                        {providers.map((provider) => {
                            const drawerEntry = drawer.entry?.provider === provider ? drawer.entry : null;
                            // The status drawer looks for the profile in its account
                            const drawerAccount = drawerEntry && { ...drawerEntry.account, game_profiles: [drawerEntry.profile] };

                            return <ProviderContexts key={provider.key} provider={provider}>
                                {entries.filter((entry) => entry.provider === provider).map((entry) => (
                                    <div key={entry.key} ref={(node) => { cards.current[entry.key] = node; }} style={{ minWidth: 0 }}>
                                        <DashboardCard
                                            entry={entry}
                                            status={statuses[entry.key]}
                                            onRefresh={() => loadStatus(entry, { fresh: Boolean(statuses[entry.key]?.data) })}
                                            onOpenStatus={() => setDrawer({ name: "status", entry })}
                                            onOpenSettings={() => setDrawer({ name: "settings", entry })}
                                        />
                                    </div>
                                ))}
                                <GameProfileStatusDrawer
                                    open={drawerEntry !== null && drawer.name === "status"}
                                    account={drawerAccount}
                                    profileId={drawerEntry?.profile.id}
                                    onClose={() => {
                                        closeDrawer();
                                        // A Refresh of the drawer read newer data than the card has
                                        loadStatus(drawerEntry);
                                    }}
                                />
                                <GameProfileSettingsDrawer
                                    open={drawerEntry !== null && drawer.name === "settings"}
                                    account={drawerAccount}
                                    profileId={drawerEntry?.profile.id}
                                    onClose={closeDrawer}
                                    onSaved={() => load()}
                                />
                            </ProviderContexts>;
                        })}
                    </div>
                </>}
    </Flex></PageBody>;
}
