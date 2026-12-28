import { errorDetail } from "@CoreBundle/api-utils";
import useDrawerSize from "@CoreBundle/components/detail/useDrawerSize";
import { GithubOutlined } from "@ant-design/icons";
import { Alert, Button, Collapse, ConfigProvider, Drawer, Skeleton, Typography } from "antd";
import axios from "axios";
import dayjs from "dayjs";
import React from "react";

const { Link, Text } = Typography;

// Core route without host: the same URL on every subdomain
const RELEASE_NOTES_URL = '/api/release-notes';
const GITHUB_RELEASES_URL = 'https://github.com/Valdi1111/WebsiteValdi/releases';

// The headings of the notes are inside a drawer, not on a page of their own
const NOTES_THEME = { components: { Typography: { fontSizeHeading2: 18, fontSizeHeading3: 16 } } };

/**
 * @typedef {Object} ReleaseNotes
 * @property {string} version e.g. "v2.18.0"
 * @property {string|null} title null for the old releases, whose notes have none
 * @property {string} published_at ISO 8601
 * @property {string} url the release on GitHub
 * @property {string} html safe HTML, made by the backend
 */

/**
 * "What's new": the notes of the version of the site, open, and those of the versions before it.
 *
 * @param {{open: boolean, onClose: () => void}} props
 */
export default function ReleaseNotesDrawer({ open, onClose }) {
    const { size, resizable } = useDrawerSize("min(720px, 95vw)");
    /** @type {[ReleaseNotes[]|null, Function]} */
    const [releases, setReleases] = React.useState(null);
    const [error, setError] = React.useState(null);

    const load = React.useCallback(() => {
        setError(null);
        axios.get(RELEASE_NOTES_URL).then(res => setReleases(res.data), err => setError(errorDetail(err)));
    }, []);

    React.useEffect(() => {
        if (open && releases === null) {
            load();
        }
    }, [open, releases, load]);

    let content;
    if (error) {
        content = <Alert
            type="error"
            showIcon
            title="The release notes could not be loaded"
            description={error}
            action={<Button size="small" onClick={load}>Try again</Button>}
        />;
    } else if (releases === null) {
        content = <Skeleton active/>;
    } else {
        content = <ConfigProvider theme={NOTES_THEME}>
            <Collapse
                ghost
                defaultActiveKey={releases[0]?.version}
                items={releases.map(({ version, title, published_at, url, html }) => ({
                    key: version,
                    label: <>
                        <Text strong>{title ?? version}</Text>
                        <div><Text type="secondary">{version}, {dayjs(published_at).format('D MMMM YYYY')}</Text></div>
                    </>,
                    children: <Typography style={{ overflowWrap: 'anywhere' }}>
                        <div dangerouslySetInnerHTML={{ __html: html }}/>
                        <Link href={url} target="_blank"><GithubOutlined/> {version} on GitHub</Link>
                    </Typography>,
                }))}
            />
        </ConfigProvider>;
    }

    return <Drawer
        open={open}
        title="What's new"
        placement="right"
        size={size}
        resizable={resizable}
        onClose={onClose}
        extra={<Link href={GITHUB_RELEASES_URL} target="_blank">All releases</Link>}
    >
        {content}
    </Drawer>;
}
