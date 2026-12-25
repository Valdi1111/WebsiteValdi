export const ROOT_URL = "";
export const API_URL = ROOT_URL + "/api";

export const BOOKS_PER_PAGE = 20;

// Requests running at once when an action is sent for many books (adding, recreating, deleting, marking as read): most
// of them parse an EPUB on the server (a Raspberry Pi) and publish a Mercure update
export const BOOK_REQUESTS_AT_ONCE = 3;
