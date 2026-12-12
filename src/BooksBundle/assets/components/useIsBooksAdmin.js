import { useCurrentUser } from "@CoreBundle/components/user/CurrentUserContext";

/**
 * The role that unlocks the admin actions of the books pages: adding, recreating and deleting books, and creating,
 * renaming and deleting shelves. The other users of the books host (ROLE_USER_BOOKS) read.
 */
export const BOOKS_ADMIN_ROLE = "ROLE_ADMIN_BOOKS";

/**
 * Whether the logged-in user is a books admin: the admin actions are shown only then. False while the user is not
 * loaded yet (and when it could not be loaded), so an admin action never flashes for a user who may not use it. The
 * roles of GET /api/me include the inherited ones, and the server checks the role on every action anyway.
 */
export default function useIsBooksAdmin() {
    const { user } = useCurrentUser();
    return Boolean(user?.roles?.includes(BOOKS_ADMIN_ROLE));
}
