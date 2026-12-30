import ItemCover from "@BooksBundle/components/library/item/ItemCover";
import { withErrorHandling, withLoadingMessage } from "@CoreBundle/api-utils";
import { PictureOutlined, UndoOutlined, UploadOutlined } from "@ant-design/icons";
import { App, Button, ConfigProvider, Flex, Typography, Upload } from "antd";
import React from "react";

/** The limits of the server */
const TYPES = 'image/jpeg,image/png,image/webp';
const MAX_MEGABYTES = 10;

const SOURCES = { provider: 'From MangaBaka', upload: 'Uploaded' };

/**
 * The cover of a series or of a part: one of MangaBaka, an uploaded one, or the automatic one. Each choice is saved at
 * once, not with the form around it.
 *
 * @param {Object} props
 * @param {string} props.title
 * @param {?string} props.coverUrl
 * @param {'page'|'provider'|'upload'} props.source 'page' is the automatic one, from the files
 * @param {string} props.automaticLabel what the automatic one is
 * @param {boolean} props.locked chosen by hand
 * @param {() => Promise<{data: {covers: {id: number, url: string, label: string}[]}}>} props.load the ones of MangaBaka
 * @param {(cover: number) => Promise<{data: Object}>} props.choose
 * @param {(file: File) => Promise<{data: Object}>} props.upload
 * @param {() => Promise<{data: Object}>} props.reset
 * @param {(data: Object) => void} props.onChanged gets what the choice answered
 * @param {boolean} props.saving a choice is being saved: the form must wait for it
 * @param {(saving: boolean) => void} props.onSaving
 */
export default function CoverPicker({
    title, coverUrl, source, automaticLabel, locked, load, choose, upload, reset, onChanged, saving, onSaving,
}) {
    const { message } = App.useApp();
    const [covers, setCovers] = React.useState(null);
    const [loading, setLoading] = React.useState(false);
    // The form is being saved: a button with its own `disabled` does not follow the form by itself
    const { componentDisabled } = ConfigProvider.useConfig();
    const disabled = saving || componentDisabled;

    const showCovers = () => {
        setLoading(true);
        withErrorHandling(load, message)
            .then(({ data }) => setCovers(data.covers), () => {})
            .finally(() => setLoading(false));
    };

    const change = request => {
        onSaving(true);
        withLoadingMessage(request, message, {
            key: 'series-cover',
            loadingContent: 'Changing the cover...',
            successContent: 'Cover changed',
        }).then(({ data }) => onChanged(data), () => {}).finally(() => onSaving(false));
    };

    const send = file => {
        if (file.size > MAX_MEGABYTES * 1024 * 1024) {
            message.error(`The image can be at most ${MAX_MEGABYTES} MB.`);
        } else {
            change(() => upload(file));
        }
        // It is sent above
        return false;
    };

    return <Flex vertical gap={12}>
        <Flex gap={12}>
            <div className="books-card-cover" style={{ width: 90, flexShrink: 0 }}><ItemCover coverUrl={coverUrl} title={title}/></div>
            <Flex vertical gap={8} align="flex-start">
                <Typography.Text type="secondary">
                    {SOURCES[source] ?? automaticLabel}{locked && '. Chosen by hand: a refresh of the metadata keeps it'}
                </Typography.Text>
                <Button size="small" icon={<PictureOutlined/>} loading={loading} disabled={disabled} onClick={showCovers}>Choose from MangaBaka</Button>
                <Upload accept={TYPES} showUploadList={false} beforeUpload={send} disabled={disabled}>
                    <Button size="small" icon={<UploadOutlined/>} disabled={disabled}>Upload</Button>
                </Upload>
                {locked && <Button size="small" icon={<UndoOutlined/>} disabled={disabled} onClick={() => change(reset)}>
                    Back to the automatic one
                </Button>}
            </Flex>
        </Flex>
        {covers?.length === 0 && <Typography.Text type="secondary">MangaBaka has no cover for it.</Typography.Text>}
        {covers?.length > 0 && <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fill, minmax(96px, 1fr))', gap: 8 }}>
            {covers.map(cover => <Button
                key={cover.id}
                type="text"
                disabled={disabled}
                onClick={() => change(() => choose(cover.id))}
                style={{ height: 'auto', padding: 4, flexDirection: 'column', whiteSpace: 'normal', fontSize: 12 }}
            >
                <span className="books-card-cover" style={{ width: '100%' }}><img src={cover.url} alt="" loading="lazy"/></span>
                {cover.label}
            </Button>)}
        </div>}
    </Flex>;
}
