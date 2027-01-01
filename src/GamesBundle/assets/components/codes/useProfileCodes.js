import { useBackendApi } from "@GamesBundle/components/BackendApiContext";
import { useCallback, useEffect, useRef, useState } from "react";

const RELOAD = "reload";

/**
 * The redeem codes of a profile, for its page. The errors are shown by withErrorHandling, and the last list stays on the
 * screen.
 *
 * @param {string|number|null} profileId null for a profile without codes: nothing is read
 * @param {number} redeemedCount the list is read again when it changes
 * @returns {{
 *     codes: import("../BackendApi").ProfileCodes|null,
 *     failed: boolean,
 *     reloading: boolean,
 *     isPending: (code: string) => boolean,
 *     reload: () => void,
 *     confirm: (code: string) => void,
 *     undoConfirmation: (code: string) => void,
 * }} `codes` is null until the first list, and `failed` says that there is none because of an error
 */
export default function useProfileCodes(profileId, redeemedCount) {
    const api = useBackendApi();
    const [codes, setCodes] = useState(null);
    const [failed, setFailed] = useState(false);
    // What the user pressed and has no answer yet: RELOAD, or a code
    const [pending, setPending] = useState([]);
    const queueRef = useRef(Promise.resolve());

    // One request after the other: each answer is the whole list, and one that is out of order would bring back a code that
    // has just been marked
    const send = useCallback((key, request) => {
        setPending((keys) => [...keys, key]);
        queueRef.current = queueRef.current
            .then(() => request(api.withErrorHandling().codes()))
            .then((res) => {
                setCodes(res.data);
                setFailed(false);
            })
            .catch(() => setFailed(true))
            .finally(() => setPending((keys) => keys.filter((other) => other !== key)));
    }, [api]);

    useEffect(() => {
        if (profileId !== null) {
            send(null, (codesApi) => codesApi.list(profileId));
        }
    }, [send, profileId, redeemedCount]);

    return {
        codes,
        failed: failed && codes === null,
        reloading: pending.includes(RELOAD),
        isPending: (code) => pending.includes(code),
        reload: () => send(RELOAD, (codesApi) => codesApi.list(profileId)),
        confirm: (code) => send(code, (codesApi) => codesApi.confirm(profileId, code)),
        undoConfirmation: (code) => send(code, (codesApi) => codesApi.undoConfirmation(profileId, code)),
    };
}
