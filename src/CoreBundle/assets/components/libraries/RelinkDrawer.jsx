import { errorDetail } from "@CoreBundle/api-utils";
import EditDrawer from "@CoreBundle/components/detail/EditDrawer";
import { Alert, Empty, Flex, Form, Input, Radio, Skeleton, Typography } from "antd";
import React from "react";

/** The candidates drawn, and from how many a search helps */
const SHOWN = 100;
const SEARCH_FROM = 10;

/**
 * @typedef {{id: number|string, title: string, note: string}} RelinkCandidate
 */

/**
 * The candidates, as a field of the form
 *
 * @param {() => Promise<RelinkCandidate[]>} load
 * @param {string} empty what is said without any
 */
function CandidatesInput({ load, empty, value, onChange }) {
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
        return <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description={empty}/>;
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
 * "Relink": what replaces something of a library that is gone from the disk, because it was renamed or moved.
 *
 * @param {Object} props the other ones are of EditDrawer
 * @param {string} props.note what the chosen one gets
 * @param {() => Promise<RelinkCandidate[]>} props.load the likely ones first
 * @param {(target: number|string) => Promise<{data: Object}>} props.relink with the id of the chosen one
 * @param {string} [props.empty]
 */
export default function RelinkDrawer({ note, load, relink, empty = 'Nothing it could be linked to.', ...props }) {
    // Not a rule of the form: its message would be below a list that can be long
    const save = ({ target }) => (target === undefined ? Promise.reject(new Error('Choose one.')) : relink(target));

    return <EditDrawer initialValues={{}} save={save} okText="Relink" doneText="Relinked" {...props}>
        <Typography.Paragraph type="secondary">{note}</Typography.Paragraph>
        <Form.Item label="It is now" name="target" required>
            <CandidatesInput load={load} empty={empty}/>
        </Form.Item>
    </EditDrawer>;
}
