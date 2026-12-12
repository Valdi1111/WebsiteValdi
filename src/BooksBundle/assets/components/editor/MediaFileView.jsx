import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { formatBytes } from "@CoreBundle/format-utils";
import { Descriptions, Flex, Image, theme, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/**
 * A file of the working copy that does not open as text: an image is shown (on a checkerboard, so transparency
 * shows; a click opens it full screen), audio and video play, every file gets its information.
 *
 * @param {number|string} bookId
 * @param {{path: string, media_type: string, size: number, manifest_id: ?string, obfuscated: boolean, in_manifest: boolean}} file
 */
export default function MediaFileView({ bookId, file }) {
    const api = useBackendApi();
    const { token } = theme.useToken();
    const url = api.editor().fileUrl(bookId, file.path);
    const isImage = file.media_type.startsWith("image/");

    return <Flex vertical gap={16} style={{ height: "100%", overflow: "auto", padding: 16 }}>
        {isImage && <Flex
            justify="center"
            align="center"
            style={{
                minHeight: 200,
                padding: 16,
                backgroundColor: token.colorFillQuaternary,
                backgroundImage: `linear-gradient(45deg, ${token.colorFillSecondary} 25%, transparent 25%, transparent 75%, ${token.colorFillSecondary} 75%), linear-gradient(45deg, ${token.colorFillSecondary} 25%, transparent 25%, transparent 75%, ${token.colorFillSecondary} 75%)`,
                backgroundSize: "20px 20px",
                backgroundPosition: "0 0, 10px 10px",
            }}
        >
            <Image src={url} alt={file.path} style={{ maxWidth: "100%", maxHeight: "60vh", objectFit: "contain" }}/>
        </Flex>}
        {file.media_type.startsWith("audio/") && <audio controls src={url} style={{ width: "100%" }}/>}
        {file.media_type.startsWith("video/") && <video controls src={url} style={{ maxWidth: "100%", maxHeight: "60vh" }}/>}
        <Descriptions
            bordered
            size="small"
            column={1}
            styles={{ label: { whiteSpace: "nowrap", width: "1%" } }}
            items={[
                { key: "path", label: "Path", children: <Text copyable>{file.path}</Text> },
                { key: "type", label: "Media type", children: file.media_type },
                { key: "size", label: "Size", children: formatBytes(file.size) },
                {
                    key: "manifest",
                    label: "Manifest id",
                    children: file.in_manifest ? (file.manifest_id ?? <Text type="secondary">-</Text>) : <Text type="warning">Not in the manifest</Text>,
                },
                ...(file.obfuscated ? [{
                    key: "obfuscated",
                    label: "Obfuscated",
                    children: "This font is obfuscated (META-INF/encryption.xml): it is kept as it is, the readers de-obfuscate it with the book's unique identifier.",
                }] : []),
            ]}
        />
    </Flex>;
}
