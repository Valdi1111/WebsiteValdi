import OperationProgressBanner from "@CoreBundle/components/OperationProgressBanner";
import { formatCount } from "@CoreBundle/format-utils";
import { Tag, Typography } from "antd";
import React from "react";

/** The page of each series says it too */
const ERRORS_SHOWN = 20;

/**
 * An operation of the worker with the shape of Scan, in the banner the other background operations use: how far it is, and
 * what went wrong with single files.
 *
 * @param {Object} props
 * @param {Object} props.operation Scan, Conversion, MetadataRefresh or Covers
 * @param {string} props.label
 * @param {string} props.running what it is doing
 * @param {string} props.noun what `processed` counts
 * @param {React.ReactNode} [props.tags] other counts
 * @param {() => void} props.onDismiss
 * @param {React.ReactNode} [props.children] after the errors
 */
export default function OperationBanner({ operation, label, running, noun, tags, onDismiss, children }) {
    const { status, total, processed, errors, error } = operation;
    const phases = { queued: 'Queued in background...', running, completed: 'Completed', failed: 'Failed' };

    return <OperationProgressBanner
        status={status}
        label={label}
        phase={phases[status]}
        percent={total > 0 ? Math.floor(processed / total * 100) : (status === 'completed' ? 100 : 0)}
        // One that waits for its next minute has done some
        tags={(status !== 'queued' || processed > 0) && <>
            <Tag color="blue" style={{ margin: 0 }}>{noun}: {processed} / {total}</Tag>
            {tags}
        </>}
        error={error}
        onDismiss={onDismiss}
    >
        {errors.length > 0 && <div style={{ fontSize: 12 }}>
            <Typography.Text type="danger" style={{ fontSize: 'inherit' }}>{formatCount(errors.length, 'error')}</Typography.Text>
            <ul style={{ margin: 0, paddingInlineStart: 20 }}>
                {errors.slice(0, ERRORS_SHOWN).map(({ series, part, error: reason }) => <li key={`${series}/${part}`}>
                    {[series, part].filter(Boolean).join('/')}: {reason}
                </li>)}
                {errors.length > ERRORS_SHOWN && <li>and {errors.length - ERRORS_SHOWN} more</li>}
            </ul>
        </div>}
        {children}
    </OperationProgressBanner>;
}
