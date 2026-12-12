import FileManagerTreeSelect from "@CoreBundle/components/file-manager/FileManagerTreeSelect";
import { normalizeFolder } from "@AnimeBundle/components/season-folders/reorganizationPreview";
import { EditOutlined, FolderOpenOutlined } from "@ant-design/icons";
import { Flex, Input, Segmented } from "antd";
import React from "react";

// Both controls take the rest of the row, and go under the switch when the row is too narrow
const controlStyle = { flex: "1 1 320px", minWidth: 0 };

/**
 * Value of the field for a typed path: the path as the server normalizes it, undefined while nothing is typed (an
 * empty path means "no folder", never the library root)
 */
function typedFolder(text) {
    return String(text ?? "").trim() === "" ? undefined : normalizeFolder(text);
}

/**
 * The folder field of the season folder dialog: a form control (value/onChange, the child of Form.Item "folder")
 * with two modes that share one value.
 *
 * - "Choose": the library tree (CoreBundle FileManagerTreeSelect, with its "+" that creates a folder under the last
 *   clicked one). The chosen folder is shown with its full path (treeNodeLabelProp "key": the tree keys are the
 *   paths, "/Show/Stagione 1"), not only its name. A value that is not in the tree (a typed path that does not exist
 *   yet, or a folder missing on disk) is shown as it is, and nothing is selected in the tree.
 * - "Type a path": a free path, which may not exist yet: the operation creates it with every missing parent, and the
 *   preview lists them ("Will be created"). The input keeps the raw text being typed, while the value is the path
 *   normalized like the server does (normalizeFolder: leading "/", no trailing "/"), so the preview request is the
 *   same as for a chosen folder; an empty input clears the value.
 *
 * Switching mode keeps the value: a series folder can be chosen in the tree, then completed by typing
 * "/Stagione 2". The dialog always opens in "Choose" (the drawer is destroyed when hidden, and this state with it).
 * The tree stays mounted while hidden, so switching mode does not load the whole library again.
 *
 * @param {?string} value the folder
 * @param {(folder: ?string) => void} onChange
 * @param {string} apiUrl file manager endpoint of the library (BackendApi.fmUrl())
 * @param {string} [id] set by Form.Item: given to the visible control, so that the label focuses it
 * @param rest other props set by Form.Item (aria-*), given to the visible control
 */
export default function SeasonFolderPathInput({ value, onChange, apiUrl, id, ...rest }) {
    const [mode, setMode] = React.useState("choose");
    const [text, setText] = React.useState(value ?? "");
    // A value set from outside (the tree, the initial value) replaces the text; a value that is only the text
    // normalized does not, so that the "/" just typed stays
    if (typedFolder(text) !== typedFolder(value)) {
        setText(value ?? "");
    }

    const choosing = mode === "choose";
    const inputRef = React.useRef(null);
    // Switching to "Type a path" puts the caret after the path, ready to complete it (never on opening: "Choose")
    React.useEffect(() => {
        if (mode === "type") {
            inputRef.current?.focus({ cursor: "end" });
        }
    }, [mode]);

    return (
        <Flex gap={8} wrap align="flex-start">
            <Segmented
                value={mode}
                onChange={setMode}
                options={[
                    {
                        value: "choose",
                        label: "Choose",
                        icon: <FolderOpenOutlined />,
                        tooltip: "Choose a folder of the library",
                    },
                    {
                        value: "type",
                        label: "Type a path",
                        icon: <EditOutlined />,
                        tooltip: "Type the path of the folder: the folders that do not exist yet are created by the operation",
                    },
                ]}
            />
            <div style={{ ...controlStyle, display: choosing ? undefined : "none" }}>
                <FileManagerTreeSelect
                    {...(choosing ? { id, ...rest } : {})}
                    apiUrl={apiUrl}
                    value={value}
                    onChange={folder => onChange?.(folder)}
                    prefix={<FolderOpenOutlined />}
                    placeholder="Folder"
                    showSearch
                    treeLine
                    treeNodeLabelProp="key"
                    style={{ width: "100%" }}
                    styles={{
                        popup: { root: { maxHeight: 400, overflow: "auto" } },
                    }}
                />
            </div>
            {!choosing && (
                <Input
                    {...rest}
                    ref={inputRef}
                    id={id}
                    style={controlStyle}
                    value={text}
                    onChange={event => {
                        setText(event.target.value);
                        onChange?.(typedFolder(event.target.value));
                    }}
                    // The text becomes the normalized path the request uses
                    onBlur={() => setText(value ?? "")}
                    prefix={<FolderOpenOutlined />}
                    placeholder="/Series/Stagione 1"
                    allowClear
                />
            )}
        </Flex>
    );
}
