import PowershellLinkImportDrawer from "@GamesBundle/components/pulls/PowershellLinkImportDrawer";
import React from "react";

// Same hosts and page as the backend (ConveneUrl): a quick check before the request
const CONVENE_URL_PATTERN = /^https:\/\/aki-gm-resources(-oversea)?\.aki-game\.(net|com)\/aki\/gacha\/index\.html#\/record\?/i;

const INFO = {
    title: "How the link is found",
    description: (
        <ul style={{ margin: 0, paddingLeft: 18 }}>
            <li>PC only: the game writes the link of the Convene History in its log, and the command reads that log in read-only mode.</li>
            <li>The link lasts about an hour: import it right after opening the history.</li>
            <li>Convenes of the last 30 minutes or so may not be in the history yet: import again later to get them.</li>
            <li>The game only keeps the last six months: older convenes can be brought back from a backup file.</li>
        </ul>
    ),
};

/**
 * Import of the convene history from the link that the game writes in its log: the thirteen banner types are imported
 * in the background.
 */
export default function ConveneUrlImportDrawer(props) {
    const { profile } = props;

    return (
        <PowershellLinkImportDrawer
            {...props}
            info={INFO}
            historyStep={{
                title: "Open the history in the game",
                content: (
                    <>
                        Launch <strong>{profile?.game_name || "Wuthering Waves"}</strong> on your PC with the account of this profile
                        {profile?.game_uid ? <> (UID <strong>{profile.game_uid}</strong>)</> : null}, open <strong>Convene</strong> and
                        then <strong>History</strong>, and wait for the list to load.
                    </>
                ),
            }}
            placeholder="https://aki-gm-resources-oversea.aki-game.net/aki/gacha/index.html#/record?..."
            isHistoryLink={(link) => CONVENE_URL_PATTERN.test(link) && link.includes("record_id=")}
            importLink={(gameProfiles, ...args) => gameProfiles.importPullsFromUrl(...args)}
        />
    );
}
