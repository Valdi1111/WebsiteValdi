import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { normalizeFolder } from "@BooksBundle/components/library/add/bookAddFiles";
import { useIsMobile } from "@BooksBundle/components/library/list/BooksToolbar";
import uploadFile from "@CoreBundle/components/file-manager/add/uploadFile";
import createFileManagerApi from "@CoreBundle/components/file-manager/FileManagerApi";
import FileManagerTreeSelect from "@CoreBundle/components/file-manager/FileManagerTreeSelect";
import { formatBytes } from "@CoreBundle/format-utils";
import { CloseOutlined, CloudUploadOutlined, FolderOpenOutlined } from "@ant-design/icons";
import { App, Button, Flex, theme as antdTheme, Typography, Upload } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * @typedef {Object} ChosenFile
 * @property {File} file
 * @property {boolean} refused it cannot be uploaded at all, `error` says why
 * @property {?string} error why it is refused, or why its last upload failed
 * @property {?number} percent while it is being uploaded
 */

/** @returns {ChosenFile} */
function choose(file) {
    const error = /\.epub$/i.test(file.name) ? null : "Not an EPUB file";
    return { file, refused: error !== null, error, percent: null };
}

/**
 * The upload of new .epub files in "Add books": files dropped or chosen, the folder of the library they go to (the
 * picker of the file manager, with its "+" for a new folder), and "Upload", which sends them with the route of the file
 * manager (uploadFile: two at a time, the large ones in parts). The files that failed stay in the list with the reason,
 * and "Upload" tries them again; the ones that are not .epub are refused at once.
 *
 * It can be unmounted meanwhile (the drawer closes): the uploads stop.
 *
 * @param {?string} folder the folder chosen at first ("/Overlord"), null for none
 * @param {boolean} disabled
 * @param {boolean} uploading
 * @param {(uploading: boolean) => void} onUploadingChange
 * @param {(paths: string[], folder: string) => void} onUploaded at the end, the files uploaded, by path in the library:
 *        none when they all failed
 */
export default function BookUpload({ folder, disabled, uploading, onUploadingChange, onUploaded }) {
    /** @type {[ChosenFile[], Function]} */
    const [files, setFiles] = React.useState([]);
    const [target, setTarget] = React.useState(() => normalizeFolder(folder) ?? undefined);
    const mountedRef = React.useRef(true);
    const sendingRef = React.useRef(new Set());
    React.useEffect(() => {
        mountedRef.current = true;
        return () => {
            mountedRef.current = false;
            sendingRef.current.forEach(sending => sending.abort());
        };
    }, []);

    const isMobile = useIsMobile();
    const { token } = antdTheme.useToken();
    const app = App.useApp();
    const api = useBackendApi();
    const fileManager = React.useMemo(() => createFileManagerApi(api.fmUrl(), app), [api]);

    const add = file => {
        // The same name again replaces the file chosen before
        setFiles(previous => [...previous.filter(item => item.file.name !== file.name), choose(file)]);
        return false;
    };
    const remove = file => setFiles(previous => previous.filter(item => item.file !== file));
    const update = (file, values) => setFiles(previous => previous.map(item => item.file === file ? { ...item, ...values } : item));

    const ready = files.filter(item => !item.refused).map(item => item.file);

    const upload = async () => {
        onUploadingChange(true);
        const uploaded = [];
        await Promise.all(ready.map(file => new Promise(resolve => {
            update(file, { error: null, percent: 0 });
            sendingRef.current.add(uploadFile(fileManager, target, {
                file,
                data: { original_path: file.name },
                onProgress: ({ percent }) => update(file, { percent: Math.floor(percent) }),
                onSuccess: () => {
                    uploaded.push(`${target}/${file.name}`);
                    remove(file);
                    resolve();
                },
                onError: (_, { detail }) => {
                    update(file, { error: detail, percent: null });
                    resolve();
                },
            }));
        })));
        sendingRef.current.clear();
        if (!mountedRef.current) {
            return;
        }
        onUploadingChange(false);
        if (uploaded.length > 0) {
            app.message.success(uploaded.length === 1 ? "1 file uploaded" : `${uploaded.length} files uploaded`);
        }
        onUploaded(uploaded, target);
    };

    return <Flex vertical gap={8} style={{ flex: "none" }}>
        <Upload.Dragger
            // The others are chosen too when they are dropped, to say why they are refused
            accept={{ format: ".epub", filter: () => true }}
            multiple
            showUploadList={false}
            beforeUpload={add}
            fileList={[]}
            disabled={disabled || uploading}
        >
            <CloudUploadOutlined/> {isMobile ? "Upload new files" : "Upload new files: drop them here, or click to choose"}
        </Upload.Dragger>
        {files.length > 0 && <>
            <div style={{
                maxHeight: 160,
                overflowY: "auto",
                border: `${token.lineWidth}px ${token.lineType} ${token.colorBorderSecondary}`,
                borderRadius: token.borderRadius,
                padding: "4px 4px 4px 12px",
            }}>
                {files.map(({ file, error, percent }) => <Flex key={file.name} align="center" gap={8}>
                    <div style={{ flex: 1, minWidth: 0 }}>
                        <Text ellipsis={{ tooltip: file.name }} style={{ display: "block" }}>{file.name}</Text>
                        {error && <Text type="danger" style={{ fontSize: 12 }}>{error}</Text>}
                    </div>
                    <Text type="secondary" style={{ flex: "none", fontSize: 12 }}>
                        {percent === null ? formatBytes(file.size) : `Uploading ${percent}%`}
                    </Text>
                    <Button type="text" size="small" icon={<CloseOutlined/>} disabled={uploading} onClick={() => remove(file)} aria-label={`Remove ${file.name}`}/>
                </Flex>)}
            </div>
            <Flex gap={8} wrap justify="end">
                <div style={{ flex: "1 1 240px", minWidth: 0 }}>
                    <FileManagerTreeSelect
                        apiUrl={api.fmUrl()}
                        value={target}
                        onChange={setTarget}
                        startFolder={target}
                        disabled={uploading}
                        prefix={<FolderOpenOutlined/>}
                        placeholder="Folder to upload to"
                        showSearch
                        treeLine
                        treeNodeLabelProp="key"
                        style={{ width: "100%" }}
                        styles={{ popup: { root: { maxHeight: 400, overflow: "auto" } } }}
                    />
                </div>
                <Button icon={<CloudUploadOutlined/>} loading={uploading} disabled={disabled || !target || ready.length === 0} onClick={upload}>
                    {ready.length === 0 ? "Upload" : ready.length === 1 ? "Upload 1 file" : `Upload ${ready.length} files`}
                </Button>
            </Flex>
        </>}
    </Flex>;
}
