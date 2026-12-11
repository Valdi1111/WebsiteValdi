import { useBackendApi } from "@AnimeBundle/components/BackendApiContext";
import { DOWNLOAD_OUTCOME_CATALOG } from "@AnimeBundle/components/downloads/downloadCatalogs";
import { App, Checkbox, Form, Input, Modal } from "antd";
import { GlobalOutlined } from "@ant-design/icons";
import React from "react";

// Outcomes whose reason is listed episode by episode in the summary
const NOTED_OUTCOMES = ["waiting_link", "rejected_provider", "rejected_collision"];
const QUEUED_OUTCOMES = ["created", "retried", "redownload"];

/**
 * Notification summing up the {outcome, message, download} results of a request: a count per outcome, plus the
 * reason of each episode that waits for its link or was rejected.
 */
function resultsSummary(results, saved) {
    if (results.length === 0) {
        return { type: "info", title: "No episodes found", description: "The page has no episode to download." };
    }

    const counts = {};
    results.forEach(({ outcome }) => {
        counts[outcome] = (counts[outcome] ?? 0) + 1;
    });
    const notes = results
        .filter(({ outcome }) => NOTED_OUTCOMES.includes(outcome))
        .map(({ outcome, message, download }) => {
            const episode = download?.episode ?? download?.original_episode;
            return `Episode ${episode}: ${message ?? DOWNLOAD_OUTCOME_CATALOG[outcome]?.text ?? outcome}`;
        });

    return {
        type: notes.length > 0 ? "warning" : results.some(({ outcome }) => QUEUED_OUTCOMES.includes(outcome)) ? "success" : "info",
        // "Download" unchecked: the outcomes are computed but nothing is saved or queued
        title: saved ? "Download results" : "Preview: nothing was saved",
        description: (
            <>
                <div>
                    {Object.entries(counts)
                        .map(([outcome, count]) => `${DOWNLOAD_OUTCOME_CATALOG[outcome]?.text ?? outcome}: ${count}`)
                        .join(", ")}
                </div>
                {notes.length > 0 && (
                    <ul style={{ margin: "8px 0 0", paddingInlineStart: 18, maxHeight: 240, overflowY: "auto" }}>
                        {notes.map((note, index) => <li key={index}>{note}</li>)}
                    </ul>
                )}
            </>
        ),
        // Reasons to read stay until closed
        ...(notes.length > 0 ? { duration: false } : {}),
    };
}

export default function DownloadAddModal({ open, setOpen }) {
    const [confirmLoading, setConfirmLoading] = React.useState(false);
    const [form] = Form.useForm();
    const { notification } = App.useApp();
    const api = useBackendApi();

    const onSubmit = React.useCallback(data => {
        setConfirmLoading(true);
        api
            .withLoadingMessage({
                key: 'download-add-loader',
                loadingContent: 'Adding download...',
                successContent: 'Download request processed',
                // The server error messages are full sentences
                duration: 5,
            })
            .downloads()
            .add(data)
            .then(res => {
                setOpen(false);
                notification.open(resultsSummary(res.data, data.save));
            })
            // The modal stays open; withLoadingMessage already shows the error
            .catch(() => {})
            .finally(() => setConfirmLoading(false));
    }, [api, setOpen, notification]);

    return (
        <Modal
            open={open}
            title={<span>Add download</span>}
            onCancel={() => setOpen(false)}
            destroyOnHidden
            okButtonProps={{
                autoFocus: true,
                htmlType: 'submit',
            }}
            confirmLoading={confirmLoading}
            modalRender={(dom) =>
                <Form
                    form={form}
                    layout="vertical"
                    name="add_download_modal"
                    clearOnDestroy={true}
                    onFinish={data => onSubmit(data)}>
                    {dom}
                </Form>
            }
        >
            <Form.Item label="Url" name="url" rules={[{ required: true, message: 'Please input download url.' }]}>
                <Input prefix={<GlobalOutlined/>} placeholder="Url"/>
            </Form.Item>
            <Form.Item name="all" valuePropName="checked" initialValue={false}>
                <Checkbox>All episodes</Checkbox>
            </Form.Item>
            <Form.Item name="filter" valuePropName="checked" initialValue={true}>
                <Checkbox>Skip if not on trackers</Checkbox>
            </Form.Item>
            <Form.Item name="save" valuePropName="checked" initialValue={true}>
                <Checkbox>Download</Checkbox>
            </Form.Item>
        </Modal>
    );
}
