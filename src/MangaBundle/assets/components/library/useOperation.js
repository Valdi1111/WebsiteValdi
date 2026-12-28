import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import React from "react";

/** How often the state of an operation is asked for, while it waits or runs (ms) */
const REFRESH = 2000;
/** When a refresh of the metadata is looked for after the end of a scan, and again without one (ms) */
const AFTER_SCAN = [2000, 3000];

/** @param {?Object} operation Scan, ReleaseCheck, Conversion or MetadataRefresh */
export const isActive = operation => operation?.status === 'queued' || operation?.status === 'running';

/**
 * An operation of the worker, followed until its end. One that was already over when the page was opened is only in
 * `last`; one that began later is followed also when it is over at the first look.
 *
 * @param {boolean} enabled the state is for the admins only
 * @param {(api: MangaBundleAPI) => Promise<Object>} read
 * @param {(api: MangaBundleAPI, data: *) => Promise<Object>} begin
 * @param {string} key of the state in the answers
 * @returns {{shown: ?Object, last: ?Object, start: (data?: *) => Promise<boolean>, look: () => Promise<boolean>,
 *            dismiss: () => void}} `shown`: the one to show; start() tells whether it was queued; look() asks for the
 *          state, and tells whether there is one to follow
 */
function useOperation(enabled, read, begin, key) {
    const api = useBackendApi();
    const [last, setLast] = React.useState(null);
    const [followed, setFollowed] = React.useState(null);
    // The id of the last one, null without any, undefined until the first answer
    const known = React.useRef(undefined);

    const follow = React.useCallback(({ data }) => {
        const operation = data[key];
        const began = known.current !== undefined && operation !== null && operation.id !== known.current;
        known.current = operation?.id ?? null;
        setLast(operation);
        if (began || isActive(operation)) {
            setFollowed(operation.id);
            return true;
        }
        return false;
    }, [key]);
    const look = React.useCallback(() => read(api).then(follow, () => false), [api, read, follow]);

    React.useEffect(() => {
        if (enabled) {
            look();
        }
    }, [enabled, look]);

    const active = isActive(last);
    React.useEffect(() => {
        if (!active) {
            return undefined;
        }
        const timer = setInterval(look, REFRESH);
        return () => clearInterval(timer);
    }, [active, look]);

    return {
        shown: last !== null && last.id === followed ? last : null,
        last,
        // The reason of a failure (the folder is not there) is in the message
        start: data => begin(api.withErrorHandling(), data).then(answer => {
            follow(answer);
            return true;
        }, () => false),
        look,
        dismiss: () => setFollowed(null),
    };
}

const readScan = api => api.getScan();
const startScan = api => api.startScan();

/** The scan of the library shown */
export const useScan = enabled => useOperation(enabled, readScan, startScan, 'scan');

const readCheck = api => api.getReleaseCheck();
const startCheck = api => api.startReleaseCheck();

/** The check for new volumes */
export const useReleaseCheck = enabled => useOperation(enabled, readCheck, startCheck, 'check');

const readConversion = api => api.getConversion();
const startConversion = (api, partIds) => api.convert(partIds);

/** The conversion of .cbr files; start() takes the ids of the parts */
export const useConversion = enabled => useOperation(enabled, readConversion, startConversion, 'conversion');

const readRefresh = api => api.getMetadataRefresh();
const startRefresh = (api, data) => api.refreshMetadata(data);

/** The refresh of the metadata; start() takes the body of refreshMetadata() */
export const useMetadataRefresh = enabled => useOperation(enabled, readRefresh, startRefresh, 'refresh');

const readCovers = api => api.getCoverProgress();

/** The covers that the worker makes, for every library. Nobody starts it from a page: a scan does */
export const useCovers = enabled => useOperation(enabled, readCovers, readCovers, 'covers');

/**
 * A scan queues a refresh of the metadata by itself, for the new series, and the covers, right after its end: looks for
 * one of them.
 *
 * @param {?Object} scan the last one, also when its banner was dismissed. One that was over when the page was opened is
 *        left out
 * @param {() => Promise<boolean>} look the one of useMetadataRefresh() or useCovers(), which is stable
 */
export function useRefreshAfterScan(scan, look) {
    const seen = React.useRef(null);
    if (isActive(scan)) {
        seen.current = scan.id;
    }
    const ended = scan?.status === 'completed' && scan.id === seen.current ? scan.id : null;

    React.useEffect(() => {
        if (ended === null) {
            return undefined;
        }
        const [first, second] = AFTER_SCAN;
        let timer = setTimeout(() => look().then(found => {
            // Not after the page is left, which clears it
            if (!found && timer !== null) {
                timer = setTimeout(look, second);
            }
        }), first);
        return () => {
            clearTimeout(timer);
            timer = null;
        };
    }, [ended, look]);
}

/**
 * Calls `onChange` each time an operation goes on, or once it is over
 *
 * @param {?Object} operation the one shown
 * @param {() => void} onChange
 * @param {boolean} [atEnd] not while it runs
 */
export function useOperationChange(operation, onChange, atEnd = false) {
    const latest = React.useRef(onChange);
    latest.current = onChange;
    const step = operation === null || (atEnd && isActive(operation)) ? null : `${operation.id} ${operation.status} ${operation.processed}`;

    React.useEffect(() => {
        if (step !== null) {
            latest.current();
        }
    }, [step]);
}
