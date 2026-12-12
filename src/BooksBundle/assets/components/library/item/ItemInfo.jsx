import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import missingCoverUrl from "@BooksBundle/images/books-missing-cover.png";
import { DownloadOutlined, ExportOutlined } from "@ant-design/icons";
import { Col, Descriptions, Modal, Row, Space, Typography } from "antd";
import { Link } from "react-router";
import dayjs from "dayjs";
import React from "react";

/** MARC relator codes shown in their own row; the other roles go to "Other contributors" */
const ROLES = {
    ill: 'Illustration',
    trl: 'Translation',
    edt: 'Editing',
};

/**
 * Rows for the people of the book other than its authors (shown under the title), grouped by role.
 * @param {Array<{name: string, role: ?string, kind: string}>|null} creators
 * @returns {Array<Object>}
 */
function peopleItems(creators) {
    const groups = {};
    const others = [];
    for (const person of creators ?? []) {
        if (person.kind === 'creator' && (person.role === 'aut' || person.role === null)) {
            continue;
        }
        if (ROLES[person.role]) {
            (groups[person.role] ??= []).push(person.name);
        } else {
            others.push(person.role ? `${person.name} (${person.role})` : person.name);
        }
    }
    const items = Object.keys(ROLES)
        .filter(role => groups[role])
        .map(role => ({ key: `role-${role}`, label: ROLES[role], children: groups[role].join(', ') }));
    if (others.length) {
        items.push({ key: 'role-others', label: 'Other contributors', children: others.join(', '), span: 2 });
    }
    return items;
}

/**
 * Series name with the volume number ("1.00" from the database shows as "1")
 * @param {?string} series
 * @param {?string} index
 * @returns {?string}
 */
function seriesLabel(series, index) {
    if (!series) {
        return null;
    }
    return index != null ? `${series} #${Number(index)}` : series;
}

/**
 * Dropdown menu - about
 * @param id
 * @param open
 * @param setOpen
 * @returns {JSX.Element}
 * @constructor
 */
export default function ItemInfo({ id, open, setOpen }) {
    const [loading, setLoading] = React.useState(true);
    const [data, setData] = React.useState({
        path: '',
        metadata: {},
        coverUrl: null,
    });

    const api = useBackendApi();

    const afterOpenChange = React.useCallback((opened) => {
        if (!opened) {
            setLoading(true);
            setData({
                path: '',
                metadata: {},
                coverUrl: null,
            });
            return;
        }
        setLoading(true);
        api
            .withErrorHandling()
            .books()
            .getMetadata(id)
            .then(res => {
                setData({
                    path: res.data.url,
                    metadata: res.data.book_metadata,
                    coverUrl: res.data.book_metadata.cover ? res.data.book_metadata.cover_url : null,
                });
                setLoading(false);
            });
    }, [id]);

    return <Modal
        title={<Space>
            <span>About this book</span>
            {data.coverUrl &&
                <Link to={api.books().coverUrl(id)} target="_blank">
                    <ExportOutlined/>
                </Link>
            }
            <Link to={api.books().epubUrl(id)} target="_blank">
                <DownloadOutlined/>
            </Link>
        </Space>}
        footer={null}
        loading={loading}
        open={open}
        afterOpenChange={afterOpenChange}
        onCancel={() => setOpen(false)}
        destroyOnHidden
    >
        <Row gutter={[8, 8]}>
            <Col span={8}>
                <img
                    style={{ width: '100%', maxWidth: '100%', height: 'auto' }}
                    src={data.coverUrl ?? missingCoverUrl}
                    alt="Book cover"
                    loading="lazy"
                />
            </Col>
            <Col span={16}>
                <Typography.Title level={5}>{data.metadata.title}</Typography.Title>
                <Typography.Text type="secondary">{data.metadata.creator}</Typography.Text>
            </Col>
        </Row>
        <Descriptions column={2} layout="vertical" items={[
            {
                key: 1,
                label: 'Path',
                children: data.path,
                span: 2,
            },
            ...(data.metadata.series ? [{
                key: 'series',
                label: 'Series',
                children: seriesLabel(data.metadata.series, data.metadata.series_index),
                span: 2,
            }] : []),
            ...peopleItems(data.metadata.creators),
            {
                key: 2,
                label: 'Publisher',
                children: data.metadata.publisher,
            },
            {
                key: 5,
                label: 'Language',
                children: data.metadata.language,
            },
            {
                key: 3,
                label: 'Publication Date',
                // A day ("2021-03-25"): parsed as a local date, so no time zone moves it
                children: data.metadata.publication ? dayjs(data.metadata.publication).format('D MMM YYYY') : null,
            },
            {
                key: 4,
                label: 'Modified Date',
                children: data.metadata.modified ? dayjs(data.metadata.modified).format('D MMM YYYY HH:mm') : null,
            },
            {
                key: 6,
                label: 'Identifier',
                children: data.metadata.identifier,
                span: 2,
            },
            {
                key: 7,
                label: 'Copyright',
                children: data.metadata.rights,
                span: 2,
            },
        ]}/>
    </Modal>;
}
