import { DOWNLOAD_STATE_CATALOG } from "@AnimeBundle/components/downloads/downloadCatalogs";
import { ReloadOutlined } from "@ant-design/icons";
import { Alert, Button, Space, Spin, Tag, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * Shared pieces of the library check fixes (Relink, Mark as removed, Unmark, Redownload). They follow the season
 * folder reorganization: the server preview of exactly what will be done (useReorganizationPreview), shown row by row
 * with what changes highlighted, a confirmation with a summary, and the execution of that preview only (its
 * fingerprint, useReorganizationApply). Here the rows are chosen by the user, so each drawer has one table that merges
 * the rows to choose from with the preview of the chosen ones.
 */

// Long paths wrap anywhere: a file name has no spaces to break at
export const breakAll = { wordBreak: "break-all" };
export const small = { fontSize: 12 };

const isDigit = char => typeof char === "string" && char >= "0" && char <= "9";

/**
 * Splits `after` into [unchanged start, changed part, unchanged end] compared with `before`. A number is never cut:
 * "Show_Ep_12_SUB_ITA.mp4" → "Show_Ep_13_SUB_ITA.mp4" changes "13", not "3". When the change is only a removal, the
 * whole value counts as changed (there would be nothing to highlight).
 *
 * @param {?string} before
 * @param {?string} after
 * @returns {[string, string, string]}
 */
export function diffParts(before, after) {
    const a = before ?? "";
    const b = after ?? "";
    if (a === b) {
        return [b, "", ""];
    }
    const max = Math.min(a.length, b.length);
    let start = 0;
    while (start < max && a[start] === b[start]) {
        start++;
    }
    let end = 0;
    while (end < max - start && a[a.length - 1 - end] === b[b.length - 1 - end]) {
        end++;
    }
    // Widen the change to the whole numbers it touches
    while (start > 0 && isDigit(b[start - 1]) && (isDigit(b[start]) || isDigit(a[start]))) {
        start--;
    }
    while (end > 0 && isDigit(b[b.length - end]) && (isDigit(b[b.length - end - 1]) || isDigit(a[a.length - end - 1]))) {
        end--;
    }
    const changed = b.slice(start, b.length - end);
    if (changed === "") {
        return ["", b, ""];
    }
    return [b.slice(0, start), changed, b.slice(b.length - end)];
}

/**
 * A value after the change, with the part that differs from before highlighted (nothing when it does not change)
 */
export function DiffText({ before, after, type, style }) {
    const [start, changed, end] = diffParts(before, after);
    return (
        <Text type={type} style={style}>
            {start}
            {changed !== "" && <Text mark>{changed}</Text>}
            {end}
        </Text>
    );
}

/**
 * A download state as a tag
 */
export function StateTag({ state }) {
    const config = DOWNLOAD_STATE_CATALOG[state];
    return (
        <Tag color={config?.color} icon={config?.icon} style={{ marginInlineEnd: 0 }}>
            {config?.text ?? state ?? "-"}
        </Tag>
    );
}

/**
 * "Not selected" for the cells a row has only in the preview, while it is not ticked
 */
export function NotSelected() {
    return <Text type="secondary" style={small}>Not selected: nothing changes.</Text>;
}

/**
 * Placeholder of a preview cell while the preview of the current selection is loading
 */
export function Updating() {
    return <Text type="secondary" style={small}>Updating the preview...</Text>;
}

/**
 * The top of a fix preview: why there is nothing to show (nothing ticked, a failed request, the first load) or the
 * counters, the blocking errors and the warnings of the shown plan, dimmed while it is not the preview of the current
 * selection. The rows are in the table of the drawer, not here.
 *
 * @param preview the useReorganizationPreview() result
 * @param {?string} applyError message of the last failed execution of this selection
 * @param {() => void} onDismissApplyError called when the user reloads the preview: the failure belongs to the
 *        preview it was shown with
 * @param {string} incompleteText shown while nothing is ticked
 * @param {(plan: Object) => React.ReactNode} renderCounters the counter tags of a plan
 * @param {number} rowErrors errors on single rows of the shown plan
 * @param {number} rowWarnings warnings on single rows of the shown plan
 * @param {string} blockedText title of the alert shown when the plan cannot be applied
 * @param {string} issuesColumn title of the table column with the errors and warnings of each row
 */
export function FixPreviewHeader({
    preview,
    applyError = null,
    onDismissApplyError,
    incompleteText,
    renderCounters,
    rowErrors = 0,
    rowWarnings = 0,
    blockedText = "Blocking errors: nothing can be applied until they are solved",
    issuesColumn = "Issues",
}) {
    const { requestKey, plan, error, loading, fresh } = preview;
    const reload = () => {
        onDismissApplyError?.();
        preview.reload();
    };

    if (requestKey === null) {
        return <Alert type="info" showIcon title={incompleteText} />;
    }

    const reloadButton = (
        <Button size="small" icon={<ReloadOutlined />} onClick={reload} disabled={loading}>
            Reload preview
        </Button>
    );

    if (error !== null) {
        return (
            <Space orientation="vertical" style={{ width: "100%" }}>
                {applyError && <Alert type="error" showIcon title="The operation failed" description={applyError} />}
                <Alert type="error" showIcon title="The preview could not be loaded" description={error} action={reloadButton} />
            </Space>
        );
    }

    if (plan === null) {
        return (
            <Spin spinning description="Loading the preview...">
                <div style={{ minHeight: 60 }} />
            </Spin>
        );
    }

    const globalErrors = plan.errors ?? [];
    const globalWarnings = plan.warnings ?? [];
    const upToDate = fresh && !loading;

    return (
        <Space orientation="vertical" style={{ width: "100%", opacity: upToDate ? 1 : 0.6 }}>
            <div style={{ display: "flex", justifyContent: "space-between", alignItems: "flex-start", gap: 8, flexWrap: "wrap" }}>
                <Space wrap size={[4, 4]}>
                    {renderCounters(plan)}
                    <Tag color={globalErrors.length + rowErrors > 0 ? "error" : "default"}>Errors: {globalErrors.length + rowErrors}</Tag>
                    <Tag color={globalWarnings.length + rowWarnings > 0 ? "warning" : "default"}>Warnings: {globalWarnings.length + rowWarnings}</Tag>
                </Space>
                <Space size={8}>
                    {!upToDate && (
                        <Space size={6}>
                            <Spin size="small" />
                            <Text type="secondary">Updating the preview...</Text>
                        </Space>
                    )}
                    {reloadButton}
                </Space>
            </div>

            {applyError && <Alert type="error" showIcon title="The operation failed" description={applyError} />}

            {!plan.can_apply && (
                <Alert
                    type="error"
                    showIcon
                    title={blockedText}
                    description={(globalErrors.length > 0 || rowErrors > 0) ? (
                        <>
                            {globalErrors.map((issue, index) => <div key={index}>{issue.message}</div>)}
                            {rowErrors > 0 && <div>{rowErrors} error(s) on single rows: see the rows in red below.</div>}
                        </>
                    ) : null}
                />
            )}

            {(globalWarnings.length > 0 || rowWarnings > 0) && (
                <Alert
                    type="warning"
                    showIcon
                    title="Warnings"
                    description={
                        <>
                            {globalWarnings.map((issue, index) => <div key={index}>{issue.message}</div>)}
                            {rowWarnings > 0 && <div>{rowWarnings} warning(s) on single rows: see the {issuesColumn} column below.</div>}
                        </>
                    }
                />
            )}
        </Space>
    );
}

/**
 * Total number of errors or warnings of the rows of a plan
 *
 * @param {?Object} plan
 * @param {'errors'|'warnings'} key
 */
export function countRowIssues(plan, key) {
    return (plan?.rows ?? []).reduce((sum, row) => sum + (row[key]?.length ?? 0), 0);
}

/**
 * The rows of a plan by download id
 *
 * @param {?Object} plan
 * @returns {Map<number, Object>}
 */
export function planRowsById(plan) {
    return new Map((plan?.rows ?? []).map(row => [row.download_id, row]));
}
