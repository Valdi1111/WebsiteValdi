import { describeAmount, describeProgress, isActive } from "@CoreBundle/components/activity/activities";
import { useActivities } from "@CoreBundle/components/activity/ActivityProvider";
import RelativeTime from "@CoreBundle/components/admin/RelativeTime";
import { errorDetail } from "@CoreBundle/api-utils";
import { formatCount } from "@CoreBundle/format-utils";
import { ArrowLeftOutlined, CheckCircleOutlined, CloseCircleOutlined, ExclamationCircleOutlined, StopOutlined } from "@ant-design/icons";
import { App, Button, Divider, Empty, Flex, Progress, Spin, Typography } from "antd";
import axios from "axios";
import React from "react";
import { Link } from "react-router";

const { Text } = Typography;

const SMALL = { fontSize: 12 };

const ENDS = {
    completed: { label: 'Completed', icon: <CheckCircleOutlined/>, type: 'success' },
    failed: { label: 'Failed', icon: <CloseCircleOutlined/>, type: 'danger' },
    stopped: { label: 'Stopped', icon: <StopOutlined/>, type: 'secondary' },
    interrupted: { label: 'Interrupted: the worker stopped', icon: <ExclamationCircleOutlined/>, type: 'warning' },
};

/**
 * "Stop" of an operation that has it: the worker stops at its next step
 */
function StopButton({ site, id }) {
    const { refresh } = useActivities();
    const { message } = App.useApp();
    const [stopping, setStopping] = React.useState(false);

    const stop = () => {
        setStopping(true);
        axios.post(`/api/activity/${site}/${id}/stop`).catch(err => {
            message.error(errorDetail(err));
            setStopping(false);
        }).finally(refresh);
    };

    return <Button type="link" size="small" disabled={stopping} onClick={stop} style={{ ...SMALL, height: 'auto', padding: 0 }}>
        {stopping ? 'Stopping…' : 'Stop'}
    </Button>;
}

/**
 * @param {string} site
 * @param {import("@CoreBundle/components/activity/activities").Activity} activity
 * @param {() => void} onClose the page of the operation opens
 * @param {() => void} onDetails
 */
function ActivityRow({ site, activity, onClose, onDetails }) {
    const { title, library, link, status, processed, total, errors_count: errors, error, result, ended_at: endedAt } = activity;
    const active = isActive(activity);
    const end = ENDS[status];

    return <div>
        <Flex justify="space-between" align="baseline" gap={8}>
            <Text ellipsis style={{ minWidth: 0 }}>
                <Text strong>{link ? <Link to={link} onClick={onClose}>{title}</Link> : title}</Text>
                {library && <Text type="secondary"> {library.name}</Text>}
            </Text>
            <Text type="secondary" style={{ ...SMALL, flexShrink: 0 }}>
                {active ? describeProgress(activity) : <RelativeTime iso={endedAt}/>}
            </Text>
        </Flex>
        {active && (status === 'running' || processed > 0) && <Progress
            // Without a total the whole bar moves
            percent={total ? Math.floor(processed / total * 100) : 100}
            status="active"
            showInfo={false}
            size={{ height: 4 }}
            aria-label={title}
        />}
        <Flex justify="space-between" align="baseline" gap={8} style={SMALL}>
            <div style={{ minWidth: 0, overflowWrap: 'anywhere' }}>
                {end && <Text style={SMALL}>
                    <Text type={end.type} style={SMALL}>{end.icon}</Text> {[
                        end.label,
                        status !== 'completed' && total > 0 && describeAmount(activity),
                        result,
                    ].filter(Boolean).join(', ')}
                </Text>}
                {errors > 0 && <Text type="danger" style={SMALL}>{end && ', '}{formatCount(errors, 'error')}</Text>}
                {error && <Text type="danger" style={{ ...SMALL, display: 'block' }}>{error}</Text>}
            </div>
            {active && activity.can_stop && <StopButton site={site} id={activity.id}/>}
            {activity.has_details && <Button type="link" size="small" onClick={onDetails} style={{ ...SMALL, height: 'auto', padding: 0 }}>Details</Button>}
        </Flex>
    </div>;
}

/**
 * What a run that ended leaves to look at: its errors, the items to correct with their links
 */
function ActivityDetails({ site, activity, onClose, onBack }) {
    /** @type {[?{title: string, items: {text: string, link: ?string}[]}[], Function]} */
    const [groups, setGroups] = React.useState(null);
    const [error, setError] = React.useState(null);
    React.useEffect(() => {
        axios.get(`/api/activity/${site}/${activity.id}`).then(({ data }) => setGroups(data.groups), err => setError(errorDetail(err)));
    }, [site, activity.id]);

    return <>
        <Flex align="center" gap={4} style={{ marginBottom: 8 }}>
            <Button type="text" size="small" icon={<ArrowLeftOutlined/>} onClick={onBack} aria-label="Back to the operations"/>
            <Text strong ellipsis>{[activity.title, activity.library?.name].filter(Boolean).join(', ')}</Text>
        </Flex>
        {error && <Text type="danger">{error}</Text>}
        {!error && groups === null && <Flex justify="center" style={{ padding: 16 }}><Spin/></Flex>}
        {groups?.map(({ title, items }) => <div key={title} style={{ ...SMALL, marginBottom: 8, overflowWrap: 'anywhere' }}>
            <Text type="secondary" style={SMALL}>{title}</Text>
            <ul style={{ margin: 0, paddingInlineStart: 20 }}>
                {items.map(({ text, link }, index) => <li key={index}>
                    {link ? <Link to={link} onClick={onClose}>{text}</Link> : text}
                </li>)}
            </ul>
        </div>)}
    </>;
}

/**
 * The operations of the worker, or the details of one of them.
 *
 * @param {string} site
 * @param {() => void} onClose
 */
export default function ActivityPanel({ site, onClose }) {
    const { activities } = useActivities();
    const [shown, setShown] = React.useState(null);

    if (shown !== null) {
        return <ActivityDetails site={site} activity={shown} onClose={onClose} onBack={() => setShown(null)}/>;
    }
    if (activities === null) {
        return <Flex justify="center" style={{ padding: 16 }}><Spin/></Flex>;
    }
    if (activities.length === 0) {
        return <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description="Nothing ran in the last day"/>;
    }
    return activities.map((activity, index) => <React.Fragment key={activity.id}>
        {index > 0 && <Divider style={{ margin: '8px 0' }}/>}
        <ActivityRow site={site} activity={activity} onClose={onClose} onDetails={() => setShown(activity)}/>
    </React.Fragment>);
}
