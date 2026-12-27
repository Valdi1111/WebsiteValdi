import { baseName } from "@BooksBundle/components/editor/BookBrowser";
import { useEditor } from "@BooksBundle/components/editor/EditorContext";
import { CloseCircleFilled, InfoCircleFilled, WarningFilled } from "@ant-design/icons";
import { Empty, Table, Tooltip, Typography, theme } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * A list of problems found in the files of the book (README §6.8), shared by the tools that report some (the
 * well-formedness check, EPUBCheck...): one row each, its severity, file, line and message; a click opens the file
 * at that line (openAt of the editor).
 *
 * @param {Array<{path: ?string, line?: ?number, column?: ?number, severity: "error"|"warning"|"info", message: string, source?: string}>} problems
 *   path null for a problem of the whole book; line and column from 1, the column in characters
 * @param {boolean} [loading]
 * @param {string} [emptyText]
 */
export default function ProblemList({ problems, loading = false, emptyText = "No problems found" }) {
    const { openAt } = useEditor();
    const { token } = theme.useToken();
    // Two problems may share a place and a message: the position in the list tells the rows apart
    const rows = React.useMemo(() => problems.map((problem, index) => ({ ...problem, key: index })), [problems]);

    const icons = {
        error: <CloseCircleFilled style={{ color: token.colorError }}/>,
        warning: <WarningFilled style={{ color: token.colorWarning }}/>,
        info: <InfoCircleFilled style={{ color: token.colorInfo }}/>,
    };
    const columns = [
        {
            key: "severity",
            width: 32,
            render: (_, problem) => <Tooltip title={problem.severity}>{icons[problem.severity] ?? icons.info}</Tooltip>,
        },
        {
            key: "file",
            title: "File",
            width: 200,
            ellipsis: { showTitle: false },
            render: (_, problem) => problem.path
                ? <Tooltip title={problem.path} mouseEnterDelay={0.6}><span>{baseName(problem.path)}</span></Tooltip>
                : <Text type="secondary">Book</Text>,
        },
        {
            key: "line",
            title: "Line",
            width: 80,
            render: (_, problem) => problem.line ? `${problem.line}${problem.column ? `:${problem.column}` : ""}` : "",
        },
        {
            key: "message",
            title: "Message",
            render: (_, problem) => <span>
                {problem.message}
                {problem.source && <Text type="secondary"> ({problem.source})</Text>}
            </span>,
        },
    ];

    return <Table
        className="book-editor-problems"
        size="small"
        rowKey="key"
        columns={columns}
        dataSource={rows}
        loading={loading}
        pagination={false}
        // The message keeps some width on a phone, or in a narrow panel
        scroll={{ x: 640 }}
        sticky
        locale={{ emptyText: <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description={emptyText}/> }}
        onRow={problem => ({
            onClick: () => problem.path && openAt(problem.path, { line: problem.line ?? 1, column: problem.column ?? 1 }),
            style: { cursor: problem.path ? "pointer" : "default" },
        })}
    />;
}
