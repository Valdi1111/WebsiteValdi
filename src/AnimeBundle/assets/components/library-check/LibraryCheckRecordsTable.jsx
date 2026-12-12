import {
    DOWNLOAD_FILE_STATUS_CATALOG,
    DOWNLOAD_REMOVED_TAG,
    DOWNLOAD_STATE_CATALOG,
    PROVIDER_CATALOG,
} from "@AnimeBundle/components/downloads/downloadCatalogs";
import { formatOffset } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { joinPath, LibraryCheckClassTag } from "@AnimeBundle/components/library-check/libraryCheckCatalogs";
import { formatBytes, formatDateTimeFromIso } from "@CoreBundle/format-utils";
import { CheckOutlined, FolderOutlined } from "@ant-design/icons";
import { Button, Space, Table, Tag, Tooltip, Typography } from "antd";
import { libraryPath, placeDiffers } from "@AnimeBundle/components/libraryPaths";
import React from "react";

const { Text } = Typography;

// Long paths wrap anywhere: a file name has no spaces to break at
const breakAll = { wordBreak: "break-all" };
const small = { fontSize: 12 };

/**
 * Where the reorganization would compute the file of a blocked record, and with which season folder
 */
const BLOCKING_ASSOCIATION_TEXT = {
    current: "with the current season folder",
    proposed: "with the proposed season folder",
};

// Null-safe comparisons of a record and where it should be (a value may be null, e.g. no file name)
const differs = (current, expected) => (current ?? "") !== (expected ?? "");

function CatalogTag({ catalog, value }) {
    const config = catalog[value];
    const tag = <Tag color={config?.color} icon={config?.icon} style={{ marginInlineEnd: 0 }}>{config?.text ?? value}</Tag>;
    return config?.description ? <Tooltip title={config.description}>{tag}</Tooltip> : tag;
}

/**
 * "#id" opening the download details (where Retry and the season folder of the download are)
 */
function DownloadLink({ id, onOpen }) {
    return (
        <Button type="link" size="small" style={{ padding: 0, height: "auto" }} onClick={() => onOpen(id)}>
            #{id}
        </Button>
    );
}

/**
 * The record as it is now: its file, its folder, whether they are on disk, its "removed" mark with its date, and its
 * episode numbers
 */
function CurrentCell({ record }) {
    const episodeDiffers = differs(record.episode, record.original_episode);
    const fileDiffers = record.original_file && differs(record.file, record.original_file);
    return (
        <>
            <div style={breakAll}>
                {record.file ?? <Text type="secondary">No file name</Text>}
            </div>
            <div style={breakAll}>
                <Text type="secondary" style={small}><FolderOutlined /> {record.folder ? libraryPath(record.library, record.folder) : "-"}</Text>
            </div>
            <Space size={[4, 4]} wrap style={{ marginTop: 2 }}>
                {record.file_status && <CatalogTag catalog={DOWNLOAD_FILE_STATUS_CATALOG} value={record.file_status} />}
                {record.folder_exists === false && (
                    <Tooltip title="The folder of the record does not exist on disk.">
                        <Tag color="red" style={{ marginInlineEnd: 0 }}>Folder missing</Tag>
                    </Tooltip>
                )}
                {record.removed_at && (
                    <Tooltip title={DOWNLOAD_REMOVED_TAG.description}>
                        <Tag color={DOWNLOAD_REMOVED_TAG.color} icon={DOWNLOAD_REMOVED_TAG.icon} style={{ marginInlineEnd: 0 }}>
                            {DOWNLOAD_REMOVED_TAG.text}
                        </Tag>
                    </Tooltip>
                )}
            </Space>
            {record.removed_at && (
                <div>
                    <Text type="secondary" style={small}>Marked as removed on {formatDateTimeFromIso(record.removed_at)}</Text>
                </div>
            )}
            <div>
                <Text type="secondary" style={small}>
                    Episode {record.episode ?? "-"}
                    {episodeDiffers && ` (provider page: ${record.original_episode ?? "-"})`}
                </Text>
            </div>
            {fileDiffers && (
                <div style={breakAll}>
                    <Text type="secondary" style={small}>Provider name: {record.original_file}</Text>
                </div>
            )}
        </>
    );
}

/**
 * Every issue of the record with its reason, the other records on the same file and the file in the way
 */
function IssuesCell({ record, onOpenDownload }) {
    const duplicateOf = record.duplicate_of ?? [];
    const blocking = record.blocking ?? null;
    return (
        <Space orientation="vertical" size={4} style={{ width: "100%" }}>
            {(record.issues ?? []).map((issue, index) => (
                <div key={index}>
                    <LibraryCheckClassTag value={issue.class} />
                    {issue.message && <div style={small}>{issue.message}</div>}
                </div>
            ))}
            {duplicateOf.length > 0 && (
                <div style={small}>
                    <Text type="secondary">Same file as </Text>
                    {duplicateOf.map((id, index) => (
                        <React.Fragment key={id}>
                            {index > 0 && ", "}
                            <DownloadLink id={id} onOpen={onOpenDownload} />
                        </React.Fragment>
                    ))}
                </div>
            )}
            {blocking && (
                <div style={{ ...small, ...breakAll }}>
                    <Text type="secondary">
                        File in the way ({BLOCKING_ASSOCIATION_TEXT[blocking.association] ?? blocking.association}):{" "}
                    </Text>
                    <Text code>{libraryPath(blocking.library, blocking.folder, blocking.file)}</Text>
                </div>
            )}
        </Space>
    );
}

/**
 * Where the record should be, with the parts that differ from now highlighted
 */
function ExpectedCell({ record }) {
    const expected = record.expected;
    if (!expected) {
        return <Text type="secondary">-</Text>;
    }
    return (
        <>
            <div style={breakAll}>
                {expected.file
                    ? <Text mark={differs(record.file, expected.file)}>{expected.file}</Text>
                    : <Text type="secondary">No file name</Text>}
            </div>
            <div style={breakAll}>
                <Text type="secondary" mark={placeDiffers(record.library, record.folder, expected.library, expected.folder)} style={small}>
                    <FolderOutlined /> {expected.folder ? libraryPath(expected.library, expected.folder) : "-"}
                </Text>
            </div>
            <div>
                <Text type="secondary" mark={differs(record.episode, expected.episode)} style={small}>
                    Episode {expected.episode ?? "-"}
                </Text>
            </div>
        </>
    );
}

/**
 * The files on disk that could be the file of the record: path, the offset that explains the name, size and date
 */
function CandidatesCell({ candidates }) {
    if (!candidates || candidates.length === 0) {
        return <Text type="secondary">None</Text>;
    }
    return (
        <Space orientation="vertical" size={6} style={{ width: "100%" }}>
            {candidates.map((candidate, index) => (
                <div key={index}>
                    <div style={breakAll}>
                        <Text code>{libraryPath(candidate.library, candidate.folder, candidate.file)}</Text>
                    </div>
                    <Space size={[6, 2]} wrap style={small}>
                        {candidate.parts ? (
                            <Tooltip title="Named as a part of a film in parts (&quot;<name>_part<N>&quot;)">
                                <Text type="secondary">film part</Text>
                            </Tooltip>
                        ) : (
                            <Tooltip title="Offset that turns the provider name of the record into this file name">
                                <Text type="secondary">offset {formatOffset(candidate.offset)}</Text>
                            </Tooltip>
                        )}
                        <Text type="secondary">{formatBytes(candidate.size) ?? "-"}</Text>
                        <Text type="secondary">{formatDateTimeFromIso(candidate.mtime, "-")}</Text>
                        {candidate.proposed && (
                            <Tooltip title="Explained by the folder and offset proposed for the series">
                                <Tag color="success" icon={<CheckOutlined />} style={{ marginInlineEnd: 0 }}>Proposed</Tag>
                            </Tooltip>
                        )}
                    </Space>
                </div>
            ))}
        </Space>
    );
}

/**
 * The records of one series that have at least one issue: the download (its id opens the details), where it is now
 * and whether its file and folder are on disk (and its "removed" mark with its date), every issue with its reason,
 * where it should be (what differs from now is highlighted) and the files that could be its file.
 *
 * @param {LibraryCheckRecord[]} records
 * @param {(id: number) => void} onOpenDownload opens the details of a download
 */
export default function LibraryCheckRecordsTable({ records, onOpenDownload }) {
    const columns = [
        {
            title: "Download",
            dataIndex: "id",
            width: 140,
            render: (id, record) => {
                const state = DOWNLOAD_STATE_CATALOG[record.state];
                const provider = PROVIDER_CATALOG[record.provider];
                return (
                    <>
                        <div>
                            <Tooltip title="Open the download details (Retry and the season folder of the download are there)">
                                <span><DownloadLink id={id} onOpen={onOpenDownload} /></span>
                            </Tooltip>
                        </div>
                        <Tag color={state?.color} icon={state?.icon} style={{ marginInlineEnd: 0 }}>{state?.text ?? record.state}</Tag>
                        {record.provider && (
                            <div><Text type="secondary" style={small}>{provider?.text ?? record.provider}</Text></div>
                        )}
                    </>
                );
            },
        },
        {
            title: <Tooltip title="Folder, file and episode of the record now, and whether they are on disk">Current</Tooltip>,
            key: "current",
            render: (_, record) => <CurrentCell record={record} />,
        },
        {
            title: "Issues",
            key: "issues",
            width: 320,
            render: (_, record) => <IssuesCell record={record} onOpenDownload={onOpenDownload} />,
        },
        {
            title: <Tooltip title="Where the record should be: the parts that differ from now are highlighted">Expected</Tooltip>,
            key: "expected",
            render: (_, record) => <ExpectedCell record={record} />,
        },
        {
            title: <Tooltip title="Files on disk that could be the file of this record">Candidates</Tooltip>,
            key: "candidates",
            render: (_, record) => <CandidatesCell candidates={record.candidates} />,
        },
    ];

    return (
        <Table
            size="small"
            rowKey="id"
            columns={columns}
            dataSource={records}
            scroll={{ x: 1300 }}
            pagination={records.length > 50 ? { pageSize: 50, size: "small", showSizeChanger: false } : false}
        />
    );
}
