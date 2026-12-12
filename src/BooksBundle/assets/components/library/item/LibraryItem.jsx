import { useBookDetail } from "@BooksBundle/components/library/detail/BookDetailContext";
import ItemCover from "@BooksBundle/components/library/item/ItemCover";
import ItemProgress from "@BooksBundle/components/library/item/ItemProgress";
import useBookActions from "@BooksBundle/components/library/item/useBookActions";
import { useNavigate } from "react-router";
import { Card, Dropdown } from "antd";
import React from "react";
import {
    DeleteOutlined,
    EllipsisOutlined,
    ExportOutlined,
    InfoCircleOutlined,
    RedoOutlined
} from "@ant-design/icons";

/**
 * @typedef {{id: int, url: string, shelf_id: int, book_metadata: {cover: bool, cover_url: ?string, title: string, creator: string}, book_progress: {position: ?string, current: int, total: int, fraction: double}|null}} BookProps
 */

/**
 * @param {{hide_shelf: boolean|undefined, book: BookProps}} props
 * @returns {JSX.Element}
 * @constructor
 */
export default function LibraryItem(props) {
    const hide_shelf = props.hide_shelf | false;
    const { id, shelf_id } = props.book;
    const { cover, cover_url, title, creator } = props.book.book_metadata;
    const [fraction, setFraction] = React.useState(props.book.book_progress?.fraction ?? 0);

    const navigate = useNavigate();
    const { openBookDetail } = useBookDetail();
    const { confirmRecreate, confirmDelete } = useBookActions();

    function setRead(val) {
        setFraction(val ? 1.0 : 0.0);
    }

    const dropdownItems = React.useMemo(() => {
        const items = [];
        if (!hide_shelf) {
            items.push({
                key: 'goToShelf',
                label: 'Go to shelf',
                icon: <ExportOutlined/>,
                disabled: !shelf_id,
                onClick: () => navigate(`/library/shelves/${shelf_id}`),
            });
        }
        items.push({
                key: 'recreate',
                label: 'Recreate',
                icon: <RedoOutlined/>,
                onClick: () => confirmRecreate(id, title),
            },
            {
                key: 'delete',
                label: 'Delete',
                icon: <DeleteOutlined/>,
                danger: true,
                onClick: () => confirmDelete(id, title),
            }
        );
        return items;
    }, [hide_shelf, shelf_id, id, title, confirmRecreate, confirmDelete]);

    return <Card
        styles={{ body: { display: 'none' } }}
        cover={<ItemCover
            id={id}
            hasCover={cover}
            coverUrl={cover_url}
            title={title}
            creator={creator}
        />}
        actions={[
            <ItemProgress id={id} fraction={fraction} setRead={setRead}/>,
            <InfoCircleOutlined key="info" onClick={() => openBookDetail(id)}/>,
            <Dropdown destroyOnHidden menu={{ items: dropdownItems }}>
                <EllipsisOutlined key="ellipsis"/>
            </Dropdown>,
        ]}
        hoverable
    />;
}
