import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import SeriesSearch from "@BooksBundle/components/library/series/SeriesSearch";
import { ranobeDbId, ranobeDbUrl } from "@BooksBundle/utils/shelf";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { SearchOutlined } from "@ant-design/icons";
import { Button, Checkbox, Drawer, Form, InputNumber, Space } from "antd";
import React from "react";

const RANOBEDB = {
    name: 'RanobeDB', host: 'ranobedb.org', example: 'ranobedb.org/series/2405', idOf: ranobeDbId, url: ranobeDbUrl,
};

/**
 * The series of a shelf, or of a section of its page, on RanobeDB, in a Form.Item: its number, and a search that writes the number. The field
 * `ranobedb_manual` of the form tells the server that an admin chose it, also when the number was there already.
 *
 * @param {Object} props the other ones are of the Form.Item, for the field
 * @param {string} props.title of the shelf, which is searched when the search opens
 * @param {?number} props.value
 * @param {(value: ?number) => void} props.onChange
 */
export default function RanobeDbInput({ title, value, onChange, ...props }) {
    const api = useBackendApi().shelves();
    const { size, resizable } = useDrawerSize("min(720px, 95vw)");
    const form = Form.useFormInstance();
    const [open, setOpen] = React.useState(false);
    // {id, title}: the number alone does not tell which one was chosen
    const [chosen, setChosen] = React.useState(null);

    const choose = (id, seriesTitle) => {
        setChosen({ id, title: seriesTitle });
        onChange(id);
        form.setFieldValue('ranobedb_manual', true);
        setOpen(false);
    };

    return <>
        <Form.Item name="ranobedb_manual" valuePropName="checked" hidden><Checkbox/></Form.Item>
        <Space.Compact block>
            <InputNumber min={1} precision={0} controls={false} placeholder="2405" style={{ width: '100%' }} value={value} onChange={onChange} {...props}/>
            <Button icon={<SearchOutlined/>} onClick={() => setOpen(true)}>Search</Button>
        </Space.Compact>
        {value > 0 && <a href={ranobeDbUrl(value)} target="_blank" rel="noreferrer">
            {(chosen?.id === value && chosen.title) || `ranobedb.org/series/${value}`}
        </a>}
        <Drawer
            open={open}
            title={`RanobeDB series of “${title}”`}
            placement="right"
            size={size}
            resizable={resizable}
            destroyOnHidden
            onClose={() => setOpen(false)}
        >
            <SeriesSearch
                site={RANOBEDB}
                title={title}
                currentId={value}
                search={api.searchRanobeDb}
                button={(id, seriesTitle) => <Button onClick={() => choose(id, seriesTitle)}>Choose</Button>}
            />
        </Drawer>
    </>;
}
