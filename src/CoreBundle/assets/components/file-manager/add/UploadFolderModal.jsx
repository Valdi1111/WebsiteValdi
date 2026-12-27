import uploadFile from "@CoreBundle/components/file-manager/add/uploadFile";
import useFreeSpaceCheck from "@CoreBundle/components/file-manager/add/useFreeSpaceCheck";
import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import { formatBytes } from "@CoreBundle/format-utils";
import { CloudUploadOutlined } from "@ant-design/icons";
import { App, Modal, Upload } from "antd";
import React from "react";

export default function UploadFolderModal({ visible, setVisible }) {
    const [fileList, setFileList] = React.useState([]);
    const { message } = App.useApp();

    const { api, selectedFolder, reloadFolders, reloadFiles } = useFileManager();
    const fits = useFreeSpaceCheck(fileList);

    const getExtraData = React.useCallback(file => {
        return {
            original_path: file.webkitRelativePath
        };
    }, []);

    const beforeUpload = async (file, files) => {
        if (file.webkitRelativePath && file.webkitRelativePath.includes("/")) {
            return await fits(files) || Upload.LIST_IGNORE;
        }
        // Stop files upload: empty webkitRelativePath
        message.error(`Files are not supported: ${file.name}`);
        return Upload.LIST_IGNORE;
    };

    const onChange = React.useCallback(info => {
        const newFileList = [...info.fileList];
        if (info.file && info.file.status === 'error') {
            const index = newFileList.findIndex(file => file.uid === info.file.uid);
            if (index !== -1 && newFileList[index].response?.detail) {
                newFileList[index].response = newFileList[index].response.detail;
            }
        }
        setFileList(newFileList);

        // Update folders and files when batch is complete
        if (newFileList.length > 0 && newFileList.every(file => file.status === 'done' || file.status === 'error')) {
            reloadFolders();
            reloadFiles();
        }
    }, [reloadFolders, reloadFiles]);

    const uploading = fileList.some(file => file.status === 'uploading');

    return <Modal
        open={visible}
        title={<span>Upload folder</span>}
        footer={null}
        onCancel={() => setVisible(false)}
        afterClose={() => setFileList([])}
        destroyOnHidden
        // Closing it stops the uploads: a large file takes a while, and a click beside the window is easily done
        mask={{ closable: !uploading }}
    >
        <Upload.Dragger
            customRequest={options => uploadFile(api, selectedFolder.id, options)}
            beforeUpload={beforeUpload}
            data={getExtraData}
            fileList={fileList}
            onChange={onChange}
            directory
            pastable
            showUploadList={{
                extra: ({size = 0}) => <span className="ant-upload-hint"> ({formatBytes(size)})</span>,
            }}
        >
            <p className="ant-upload-drag-icon">
                <CloudUploadOutlined />
            </p>
            <p className="ant-upload-text">Click or drag folder to this area to upload</p>
            <p className="ant-upload-hint">Support for a single or bulk upload.</p>
        </Upload.Dragger>
    </Modal>;
}
