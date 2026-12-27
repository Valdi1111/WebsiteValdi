import { useBackendApi } from "@MangaBundle/components/BackendApiContext";
import { isNovel } from "@MangaBundle/components/list/listMangaCatalogs";
import EditDrawer from "@MangaBundle/components/series/EditDrawer";
import { Form, Select } from "antd";
import React from "react";

/**
 * "Edit link": the series, or the shelf of a light novel, an entry of the list is linked to.
 *
 * @param {Object} props
 * @param {Object} props.detail ListEntryDetail
 * @param {boolean} props.open
 * @param {() => void} props.onClose
 * @param {(detail: Object) => void} props.onSaved ListEntryDetail
 */
export default function ListLinkDrawer({ detail: { entry, owned }, open, ...props }) {
    const { tracker, id, media_type: mediaType } = entry;
    const api = useBackendApi();
    const [targets, setTargets] = React.useState(null);

    React.useEffect(() => {
        if (open) {
            setTargets(null);
            api.withErrorHandling().getLinkTargets(tracker, id).then(({ data }) => setTargets(data.targets), () => {});
        }
    }, [api, open, tracker, id]);

    // Until the others arrive, the one it has: its id would show instead
    const options = targets ?? (owned ? [owned] : []);

    return <EditDrawer
        title="Edit link"
        open={open}
        initialValues={{ target: owned?.id }}
        save={({ target }) => api.setListLink(tracker, id, target ?? null)}
        {...props}
    >
        <Form.Item
            label={isNovel(mediaType) ? "Shelf" : "Series"}
            name="target"
            extra="Empty: you do not own it. The search by title does not change your choice."
        >
            <Select
                allowClear
                showSearch={{ optionFilterProp: "label" }}
                loading={targets === null}
                placeholder="Not owned"
                options={options.map(({ id: value, title, place }) => ({ value, label: place ? `${title} (${place})` : title }))}
            />
        </Form.Item>
    </EditDrawer>;
}
