import { useCurrentUser } from "@CoreBundle/components/user/CurrentUserContext";

/**
 * The role that unlocks the write actions of the videos file manager. The other users of the videos host
 * (ROLE_USER_VIDEOS) browse, watch and download.
 */
export const VIDEOS_ADMIN_ROLE = "ROLE_ADMIN_VIDEOS";

/**
 * Whether the logged-in user is a videos admin: the write actions are shown only then. False while the user is not
 * loaded yet (and when it could not be loaded), so a write action never flashes for a user who may not use it. The
 * roles of GET /api/me include the inherited ones, and the server checks the role on every action anyway.
 */
export default function useIsVideosAdmin() {
    const { user } = useCurrentUser();
    return Boolean(user?.roles?.includes(VIDEOS_ADMIN_ROLE));
}
