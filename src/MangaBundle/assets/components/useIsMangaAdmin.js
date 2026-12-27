import { useCurrentUser } from "@CoreBundle/components/user/CurrentUserContext";

/**
 * The role that unlocks the write actions of the manga: the libraries, the scan, the corrections of the series and of the
 * parts, and the write actions of the file manager. The other users of the manga host (ROLE_USER_MANGA) read.
 */
export const MANGA_ADMIN_ROLE = "ROLE_ADMIN_MANGA";

/**
 * Whether the logged-in user is a manga admin: the write actions are shown only then. False while the user is not
 * loaded yet (and when it could not be loaded), so a write action never flashes for a user who may not use it. The
 * roles of GET /api/me include the inherited ones, and the server checks the role on every action anyway.
 */
export default function useIsMangaAdmin() {
    const { user } = useCurrentUser();
    return Boolean(user?.roles?.includes(MANGA_ADMIN_ROLE));
}
