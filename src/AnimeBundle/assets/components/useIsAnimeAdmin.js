import { useCurrentUser } from "@CoreBundle/components/user/CurrentUserContext";

/**
 * The role that unlocks the actions of the anime pages (downloads, retries, season folders, list refreshes, recovery,
 * library check). The other users of the anime host (ROLE_USER_ANIME) only read.
 */
export const ANIME_ADMIN_ROLE = "ROLE_ADMIN_ANIME";

/**
 * Whether a user (as GET /api/me answers it) is an anime admin. Its roles include the ones inherited through the role
 * hierarchy, so an inherited ROLE_ADMIN_ANIME counts too.
 *
 * @param {?{roles: string[]}} user
 */
export function isAnimeAdmin(user) {
    return Boolean(user?.roles?.includes(ANIME_ADMIN_ROLE));
}

/**
 * Whether the logged-in user is an anime admin: the admin actions of the pages and of the detail drawer are shown
 * only then. False while the user is not loaded yet (and when it could not be loaded), so an admin action never
 * flashes for a user who may not use it. The server checks the role on every action anyway.
 */
export default function useIsAnimeAdmin() {
    const { user } = useCurrentUser();
    return isAnimeAdmin(user);
}
