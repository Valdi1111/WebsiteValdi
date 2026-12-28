import { errorDetail } from "@CoreBundle/api-utils";
import EditDrawer from "@MangaBundle/components/shared/EditDrawer";
import { Alert, Empty, Flex, Form, Input, Radio, Skeleton, Typography } from "antd";
import React from "react";

/** The candidates drawn, and from how many a search helps */
const SHOWN = 100;
const SEARCH_FROM = 10;

/**
 * @typedef {{id: number, title: string, note: string}} RelinkCandidate
 */

/**
 * The candidates, as a field of the form
 *
 * @param {() => Promise<RelinkCandidate[]>} load
 */
function CandidatesInput({ load, value, onChange }) {
    const [candidates, setCandidates] = React.useState(null);
    const [error, setError] = React.useState(null);
    const [search, setSearch] = React.useState('');

    React.useEffect(() => {
        let active = true;
        load().then(list => active && setCandidates(list), err => active && setError(errorDetail(err)));
        return () => {
            active = false;
        };
        // Once: the drawer destroys it when it closes
    }, []);

    if (error) {
        return <Alert type="error" showIcon title="The list could not be loaded" description={error}/>;
    }
    if (candidates === null) {
        return <Skeleton active/>;
    }
    if (candidates.length === 0) {
        return <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Nothing it could be linked to. A new file or folder shows here after a scan."/>;
    }

    const words = search.trim().toLowerCase();
    // The chosen one stays in view
    const found = candidates.filter(({ id, title, note }) => id === value || `${title} ${note}`.toLowerCase().includes(words));
    return <Flex vertical gap={12}>
        {candidates.length >= SEARCH_FROM && <Input
            allowClear
            placeholder="Search"
            value={search}
            onChange={event => setSearch(event.target.value)}
            // Enter would send the form
            onPressEnter={event => event.preventDefault()}
            aria-label="Search"
        />}
        <Radio.Group value={value} onChange={event => onChange(event.target.value)} style={{ display: 'flex', flexDirection: 'column', gap: 12 }}>
            {found.slice(0, SHOWN).map(({ id, title, note }) => <Radio key={id} value={id}>
                <div style={{ overflowWrap: 'anywhere' }}>{title}</div>
                <Typography.Text type="secondary" style={{ fontSize: 12, overflowWrap: 'anywhere' }}>{note}</Typography.Text>
            </Radio>)}
        </Radio.Group>
        {found.length > SHOWN && <Typography.Text type="secondary">
            and {(found.length - SHOWN).toLocaleString()} more: search by name
        </Typography.Text>}
    </Flex>;
}

/**
 * "Relink": what replaces a series or a part that is gone from the disk, because it was renamed or moved.
 *
 * @param {Object} props the other ones are of EditDrawer
 * @param {string} props.note what the chosen one gets
 * @param {() => Promise<RelinkCandidate[]>} props.load the likely ones first
 * @param {(target: number) => Promise<{data: Object}>} props.relink
 */
export default function RelinkDrawer({ note, load, relink, ...props }) {
    return <EditDrawer initialValues={{}} save={({ target }) => relink(target)} okText="Relink" doneText="Relinked" {...props}>
        <Typography.Paragraph type="secondary">{note}</Typography.Paragraph>
        <Form.Item label="It is now" name="target" rules={[{ required: true, message: 'Choose one.' }]}>
            <CandidatesInput load={load}/>
        </Form.Item>
    </EditDrawer>;
}
