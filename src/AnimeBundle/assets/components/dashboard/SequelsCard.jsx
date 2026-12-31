import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { byStart, startText } from "@AnimeBundle/components/dashboard/sequelDates";
import useCardData from "@AnimeBundle/components/dashboard/useCardData";
import SyncListButton from "@AnimeBundle/components/list-anime/SyncListButton";
import { FORMAT_CATALOG } from "@AnimeBundle/components/season-folders/PlexmatchSection";
import { CatalogTag } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import LocalTable from "@CoreBundle/components/standard-table/LocalTable";
import { CloudSyncOutlined, EyeInvisibleOutlined, UndoOutlined } from "@ant-design/icons";
import { Button, Typography } from "antd";
import React from "react";

const { Link, Text } = Typography;

/**
 * The sequels that are not in the list, of the anime completed or being watched: first the ones to come, then the newest.
 * The site does not write to a tracker, so the link of a sequel opens its page there. Its row goes away at the next refresh
 * of the list, which "Sync" starts.
 *
 * "Hide" removes a sequel for good. "N hidden" shows the hidden ones instead of the others, with "Restore".
 */
export default function SequelsCard() {
    const api = useBackendApi();
    // The table reads which columns are hidden once, when it mounts: useIsMobile does not know the screen yet then
    const [onPhone] = React.useState(() => window.innerWidth < 576);

    // {tracker, read, rows}
    const request = React.useCallback(() => api.dashboard().sequels(), [api]);
    const { data, setData, loading, load, errorAlert } = useCardData(request, "sequels");
    React.useEffect(load, [load]);

    const [showHidden, setShowHidden] = React.useState(false);
    // The id of the sequel being hidden or restored
    const [saving, setSaving] = React.useState(null);
    const hiddenCount = data?.rows.filter(row => row.hidden).length ?? 0;
    // Nothing to show after the last one is restored
    const hiddenShown = showHidden && hiddenCount > 0;
    const rows = React.useMemo(() => (data?.rows ?? []).filter(row => row.hidden === hiddenShown), [data, hiddenShown]);

    const setHidden = (id, hidden) => {
        setSaving(id);
        const dashboard = api.withErrorHandling().dashboard();
        (hidden ? dashboard.hideSequel(data.tracker, id) : dashboard.restoreSequel(data.tracker, id))
            .then(() => {
                setData(known => ({ ...known, rows: known.rows.map(row => (row.id === id ? { ...row, hidden } : row)) }));
                if (hidden) {
                    setShowHidden(false);
                }
            }, () => {})
            .finally(() => setSaving(null));
    };

    const columns = [
        {
            title: "Sequel",
            dataIndex: "title",
            sorter: true,
            filterType: "text",
            render: (title, row) => (
                <>
                    <Link href={row.url} target="_blank" rel="noreferrer">{title}</Link>
                    <Text type="secondary" style={{ display: "block", fontSize: 12 }}>After {row.after.join(", ")}</Text>
                    {onPhone && row.format && <CatalogTag catalog={FORMAT_CATALOG} value={row.format} />}
                </>
            ),
        },
        {
            title: "Type",
            dataIndex: "format",
            valueType: "tags",
            filterType: "tags",
            tagCatalog: FORMAT_CATALOG,
            hidden: onPhone,
        },
        {
            title: "Start",
            dataIndex: "start_date",
            sorter: byStart,
            defaultSortOrder: "descend",
            render: date => <span style={{ whiteSpace: "nowrap" }}>{startText(date)}</span>,
        },
        {
            title: "",
            key: "actions",
            align: "right",
            render: (_, { id, title, hidden }) => {
                const label = hidden ? "Restore" : "Hide";
                return (
                    <Button
                        size={onPhone ? "middle" : "small"}
                        icon={hidden ? <UndoOutlined /> : <EyeInvisibleOutlined />}
                        loading={saving === id}
                        disabled={saving !== null}
                        onClick={() => setHidden(id, !hidden)}
                        aria-label={`${label} ${title}`}
                    >
                        {!onPhone && label}
                    </Button>
                );
            },
        },
    ];

    let emptyText;
    if (data !== null && rows.length === 0) {
        emptyText = data.read ? "Nothing to add" : "Nothing was read yet: a part of the list is read every night";
    }

    return (
        <div style={{ minWidth: 0 }}>
            <LocalTable
                title={hiddenShown ? "Hidden sequels" : "Sequels not in the list"}
                subtitle="Of the anime completed or being watched"
                columns={columns}
                dataSource={rows}
                loading={loading}
                alert={errorAlert}
                emptyText={emptyText}
                // The titles go to a new line instead of making the table wider than the card
                scroll={{ x: true }}
                onReload={load}
                extraToolbarActions={(
                    <div style={{ display: "flex", gap: 8, alignItems: "center" }}>
                        {hiddenCount > 0 && (
                            <Button
                                type={hiddenShown ? "primary" : "default"}
                                ghost={hiddenShown}
                                icon={<EyeInvisibleOutlined />}
                                onClick={() => setShowHidden(!hiddenShown)}
                                aria-pressed={hiddenShown}
                                aria-label={`${hiddenCount.toLocaleString()} hidden`}
                            >
                                {`${hiddenCount.toLocaleString()} hidden`}
                            </Button>
                        )}
                        {data !== null && (
                            <SyncListButton key={data.tracker} tracker={data.tracker} onEnd={load} icon={<CloudSyncOutlined />}>
                                Sync
                            </SyncListButton>
                        )}
                    </div>
                )}
            />
        </div>
    );
}
