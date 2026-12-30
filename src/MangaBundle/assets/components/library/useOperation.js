import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import { OPENED, useLive } from "@MangaBundle/components/live/LiveProvider";
import { isActive, isBehind } from "@MangaBundle/utils/operations";
import React from "react";

/** How often the state of an operation is asked for, while it waits or runs and no live updates come (ms) */
const REFRESH = 2000;
/** The same while they come: an update can be lost, and a worker that is killed sends none (ms) */
const REFRESH_LIVE = 15000;

/**
 * An operation of the worker, followed until its end with the live updates, also when somebody else or the night starts
 * it. One that was already over when the page was opened is only in `last`.
 *
 * @param {boolean} enabled the state is for the admins only
 * @param {(api: MangaBundleAPI) => Promise<Object>} read
 * @param {(api: MangaBundleAPI, data: *) => Promise<Object>} begin
 * @param {string} key of the state in the answers
 * @param {string} liveKey of the state in the live updates (OperationProgress)
 * @returns {{shown: ?Object, last: ?Object, start: (data?: *) => Promise<boolean>, dismiss: () => void}} `shown`: the one
 *          to show; start() tells whether it was queued
 */
function useOperation(enabled, read, begin, key, liveKey) {
    const api = useBackendApi();
    const [last, setLast] = React.useState(null);
    const [followed, setFollowed] = React.useState(null);
    // The last one, null without any, undefined until the first answer
    const known = React.useRef(undefined);

    const follow = React.useCallback(operation => {
        if (isBehind(operation, known.current)) {
            return;
        }
        const began = known.current !== undefined && operation !== null && operation.id !== known.current?.id;
        known.current = operation;
        setLast(operation);
        if (began || isActive(operation)) {
            setFollowed(operation.id);
        }
    }, []);
    const look = React.useCallback(() => read(api).then(({ data }) => follow(data[key]), () => {}), [api, read, key, follow]);

    React.useEffect(() => {
        if (enabled) {
            look();
        }
    }, [enabled, look]);

    const live = useLive(update => {
        if (enabled && update.type === OPENED) {
            look();
        } else if (enabled && update.type === 'operation' && update.key === liveKey) {
            follow(update.operation);
        }
    });
    const active = isActive(last);
    React.useEffect(() => {
        if (!active) {
            return undefined;
        }
        const timer = setInterval(look, live ? REFRESH_LIVE : REFRESH);
        return () => clearInterval(timer);
    }, [active, live, look]);

    return {
        shown: last !== null && last.id === followed ? last : null,
        last,
        // The reason of a failure (the folder is not there) is in the message
        start: data => begin(api.withErrorHandling(), data).then(answer => {
            follow(answer.data[key]);
            return true;
        }, () => false),
        dismiss: () => setFollowed(null),
    };
}

const readScan = api => api.getScan();
const startScan = api => api.startScan();

/** The scan of the library shown */
export const useScan = enabled => useOperation(enabled, readScan, startScan, 'scan', `scan.${useLibrary().libraryId}`);

const readCheck = api => api.getReleaseCheck();
const startCheck = api => api.startReleaseCheck();

/** The check for new volumes */
export const useReleaseCheck = enabled => useOperation(enabled, readCheck, startCheck, 'check', 'releases');

const readConversion = api => api.getConversion();
const startConversion = (api, partIds) => api.convert(partIds);

/** The conversion of .cbr files; start() takes the ids of the parts */
export const useConversion = enabled => useOperation(enabled, readConversion, startConversion, 'conversion', `conversion.${useLibrary().libraryId}`);

const readRefresh = api => api.getMetadataRefresh();
const startRefresh = (api, data) => api.refreshMetadata(data);

/** The refresh of the metadata; start() takes the body of refreshMetadata() */
export const useMetadataRefresh = enabled => useOperation(enabled, readRefresh, startRefresh, 'refresh', `metadata.${useLibrary().libraryId}`);

const readCovers = api => api.getCoverProgress();

/** The covers that the worker makes, for every library. Nobody starts it from a page: a scan does, and what changes files */
export const useCovers = enabled => useOperation(enabled, readCovers, readCovers, 'covers', 'covers');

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
