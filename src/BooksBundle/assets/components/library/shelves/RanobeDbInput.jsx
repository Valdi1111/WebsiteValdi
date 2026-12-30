import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import SeriesSearch from "@BooksBundle/components/library/series/SeriesSearch";
import { ranobeDbId } from "@BooksBundle/utils/shelf";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { SearchOutlined } from "@ant-design/icons";
import { Button, Drawer, InputNumber, Space, Typography } from "antd";
import React from "react";

const RANOBEDB = {
    name: 'RanobeDB', host: 'ranobedb.org', example: 'ranobedb.org/series/2405', idOf: ranobeDbId, url: id => `https://ranobedb.org/series/${id}`,
};

/**
 * The series of a shelf on RanobeDB, in a Form.Item: its number, and a search that writes the number.
 *
 * @param {Object} props the other ones are of the Form.Item, for the field
 * @param {string} props.title of the shelf, which is searched when the search opens
 * @param {?number} props.value
 * @param {(value: ?number) => void} props.onChange
 */
export default function RanobeDbInput({ title, value, onChange, ...props }) {
    const api = useBackendApi().shelves();
    const { size, resizable } = useDrawerSize("min(720px, 95vw)");
    const [open, setOpen] = React.useState(false);
    // {id, title}: the number alone does not tell which one was chosen
    const [chosen, setChosen] = React.useState(null);

    const choose = (id, seriesTitle) => {
        setChosen({ id, title: seriesTitle });
        onChange(id);
        setOpen(false);
    };

    return <>
        <Space.Compact block>
            <InputNumber min={1} precision={0} controls={false} placeholder="2405" style={{ width: '100%' }} value={value} onChange={onChange} {...props}/>
            <Button icon={<SearchOutlined/>} onClick={() => setOpen(true)}>Search</Button>
        </Space.Compact>
        {chosen?.title && chosen.id === value && <Typography.Text>{chosen.title}</Typography.Text>}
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
