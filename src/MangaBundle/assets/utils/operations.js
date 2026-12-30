/** @param {?Object} operation Scan, ReleaseCheck, Conversion, MetadataRefresh or Covers */
export const isActive = operation => operation?.status === 'queued' || operation?.status === 'running';

/**
 * Whether a state is behind the one that is already known: the answers and the live updates can come in any order.
 *
 * @param {?Object} next
 * @param {?Object} known
 * @returns {boolean} false for another run, or for none
 */
export const isBehind = (next, known) => next !== null && next.id === known?.id
    && (next.processed < known.processed || (isActive(next) && !isActive(known)));
