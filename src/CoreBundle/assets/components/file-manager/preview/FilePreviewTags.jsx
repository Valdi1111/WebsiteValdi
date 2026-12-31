import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import EntryTagsField from "@CoreBundle/components/file-manager/tags/EntryTagsField";
import { TagsOutlined } from "@ant-design/icons";
import { Descriptions, Divider } from "antd";
import React from "react";

/**
 * The tags of the file in the preview. Who may only read sees nothing for a file without tags.
 */
export default function FilePreviewTags() {
    const { selectedFile, readOnly } = useFileManager();
    if (readOnly && !selectedFile.tags?.length) {
        return null;
    }

    return <>
        <Descriptions
            title={<><TagsOutlined/> <span>Tags</span></>}
            // A field of its own for each file: what is being saved is about the one before
            items={[{ key: 'tags', children: <EntryTagsField key={selectedFile.id} entry={selectedFile}/> }]}
            column={1}
            colon={false}
            styles={{ title: { textAlign: 'center' }, root: { paddingLeft: 8, paddingRight: 8 }, content: { display: 'block' } }}
        />
        <Divider size="small"/>
    </>;
}
