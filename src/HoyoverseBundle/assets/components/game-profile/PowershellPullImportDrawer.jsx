import PowershellLinkImportDrawer from "@GamesBundle/components/pulls/PowershellLinkImportDrawer";
import React from "react";

const INFO = {
    title: "How the link is found",
    description: "PC only: the game keeps the link of the history in its local cache, and the command reads that cache in read-only mode.",
};

/**
 * Import of the history from the link of a HoYoverse game: the link holds the authkey that reads the pulls.
 */
export default function PowershellPullImportDrawer(props) {
    return (
        <PowershellLinkImportDrawer
            {...props}
            scriptGameId={props.profile?.game_id}
            info={INFO}
            historyStep={{
                title: "Open the history in the game",
                content: (
                    <>
                        Launch <strong>{props.profile?.game_name || "the game"}</strong> on your PC, press ESC, and open the{" "}
                        <strong>Warp / Wish / Signal Search History</strong> screen in the Gacha menu.
                    </>
                ),
            }}
            placeholder="https://public-operation-hkrpg-sg.hoyoverse.com/.../getGachaLog?authkey=..."
            isHistoryLink={(link) => link.includes("authkey=")}
            importLink={(gameProfiles, ...args) => gameProfiles.importPowershellPulls(...args)}
        />
    );
}
