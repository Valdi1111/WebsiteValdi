import { describeFiles, describeRemoval } from "@MangaBundle/utils/removal";
import { Checkbox, Flex, Typography } from "antd";
import React from "react";

/**
 * The confirmation of a deletion: what goes, and whether the files go too
 *
 * @param {Object} props
 * @param {Object} props.removal the answer of getRemoval()
 * @param {boolean} props.onDisk false when all of it is already gone from the disk
 * @param {(files: boolean) => void} props.onFilesChange
 */
export default function RemovalSummary({ removal, onDisk, onFilesChange }) {
    const [files, setFiles] = React.useState(false);
    const change = event => {
        setFiles(event.target.checked);
        onFilesChange(event.target.checked);
    };

    return <Flex vertical gap={12}>
        <div>{describeRemoval(removal, onDisk).map(sentence => <div key={sentence}>{sentence}</div>)}</div>
        {onDisk && <>
            <Checkbox checked={files} onChange={change}>
                <Typography.Text type={files ? 'danger' : undefined}>
                    Also delete the files from the disk. {describeFiles(removal)}
                </Typography.Text>
            </Checkbox>
            {!files && <Typography.Text type="secondary">
                The files stay on the disk, and the .mangaignore gets a line for them, so that the scan does not bring them back.
            </Typography.Text>}
        </>}
    </Flex>;
}
