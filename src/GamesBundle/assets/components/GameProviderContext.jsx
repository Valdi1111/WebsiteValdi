import React from "react";

/**
 * Descriptor of the current game provider (see each provider bundle's assets/provider.js),
 * extended with `basePath` (e.g. "/hoyoverse"). Provided by ProviderScope.
 */
export const GameProviderContext = React.createContext(null);
GameProviderContext.displayName = 'GameProviderContext';

/**
 * Extra action of the game profile card, linking to a provider page under the profile path.
 *
 * @typedef {Object} GameProfileAction
 * @property {string} key Unique among the provider's actions
 * @property {string} title Tooltip of the icon
 * @property {React.ReactElement} icon Icon element; the card adds its onClick
 * @property {(profile: Object) => boolean} [isAvailable] Whether the profile offers the action (always when missing)
 * @property {string} path Relative to the profile path, e.g. "codes" for an extraRoutes page ".../profiles/:gameProfileId/codes"
 */

/**
 * @returns {{ key: string, label: string, basePath: string, profileActions?: GameProfileAction[] } & Object} The current game provider
 */
export function useGameProvider() {
    const ctx = React.useContext(GameProviderContext);
    if (!ctx) {
        throw new Error("useGameProvider must be used inside <ProviderScope>");
    }
    return ctx;
}

export default GameProviderContext.Provider;
