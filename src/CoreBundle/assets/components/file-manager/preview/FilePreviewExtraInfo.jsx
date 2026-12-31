import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import { MoreOutlined } from "@ant-design/icons";
import { Descriptions, Tag } from "antd";
import React from "react";
import { isArray } from "chart.js/helpers";

/**
 * Asynchronously loads and renders extended metadata (e.g., EXIF, audio tags, video codec data)
 * if enabled and supported for the current file type.
 */
export default function FilePreviewExtraInfo() {
    const [extra, setExtra] = React.useState([]);
    const { api, info, selectedFile } = useFileManager();
    // Server feature flags: whether it has metadata for this file type
    const isSupported = Boolean(info?.features.meta[selectedFile.type]);

    React.useEffect(() => {
        setExtra([]);
        if (!isSupported) {
            return;
        }

        api
            .withErrorHandling()
            .fmMeta(selectedFile.id)
            .then(res => {
                setExtra(res.data.map(item => {
                    let children = item.value;
                    if (isArray(item.value)) {
                        children = <>{item.value.map((val) => <Tag key={val}>{val}</Tag>)}</>;
                    }
                    return {
                        key: item.label,
                        label: item.label,
                        children: children,
                    };
                }));
            });
    }, [selectedFile.id, selectedFile.type, isSupported, api]);

    if (!extra.length) {
        return <></>;
    }

    return (
        <Descriptions
            title={<><MoreOutlined/> <span>Extra info</span></>}
            items={extra}
            column={2}
            styles={{ title: { textAlign: 'center' }, root: {paddingLeft: 8, paddingRight: 8 } }}
        />
    );
}
