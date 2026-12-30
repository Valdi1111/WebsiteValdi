import { errorDetail } from "@CoreBundle/api-utils";
import DashboardRow from "@CoreBundle/components/dashboard/DashboardRow";
import PageBody from "@CoreBundle/components/layout/PageBody";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { useLibraries } from "@CoreBundle/components/libraries/LibrariesContext";
import { Alert, Button, Empty, Flex, Spin, Typography } from "antd";
import React from "react";

/**
 * The home page of a site with libraries, over all of them: "Continue reading", then one row for each library with what
 * was added last. The server gives the rows in their order, without the empty ones among the libraries.
 *
 * @template C, A
 * @param {() => Promise<{data: {continue: C[], libraries: {id: number, name: string, items: A[]}[]}}>} request with a
 *        stable reference: a new one is sent
 * @param {number} [version] a new one asks again; the rows stay until the answer, and also after an error
 * @param {number} itemWidth width of the cards (px)
 * @param {React.ReactNode} slider changes that width; not shown on a phone
 * @param {(item: C) => React.ReactElement} renderContinue a card with its key
 * @param {(item: A) => React.ReactElement} renderAdded a card with its key
 */
export default function DashboardPage({ request, version = 0, itemWidth, slider, renderContinue, renderAdded }) {
    const { site } = useLibraries();
    const isMobile = useIsMobile();
    const [{ data, error }, setAnswer] = React.useState({ data: null, error: null });
    // Changes to ask again
    const [attempt, setAttempt] = React.useState(0);

    React.useEffect(() => {
        let active = true;
        setAnswer(previous => ({ data: previous.data, error: null }));
        request().then(
            res => active && setAnswer({ data: res.data, error: null }),
            err => active && setAnswer(({ data }) => ({ data, error: data === null ? errorDetail(err) : null })),
        );
        return () => {
            active = false;
        };
    }, [request, attempt, version]);

    let content;
    if (error !== null) {
        content = <Alert
            type="error"
            showIcon
            title="The page could not be loaded"
            description={error}
            action={<Button size="small" onClick={() => setAttempt(previous => previous + 1)}>Retry</Button>}
        />;
    } else if (data === null) {
        content = <Flex justify="center" style={{ padding: 48 }}><Spin size="large"/></Flex>;
    } else if (data.continue.length === 0 && data.libraries.length === 0) {
        content = <Empty description="There is nothing in the libraries yet"/>;
    } else {
        content = <Flex vertical gap={isMobile ? 16 : 24}>
            {data.continue.length > 0 && <DashboardRow title="Continue reading" itemWidth={itemWidth}>
                {data.continue.map(renderContinue)}
            </DashboardRow>}
            {data.libraries.map(({ id, name, items }) => <DashboardRow
                key={id}
                title={`Recently added in ${name}`}
                to={site.paths(id).home}
                itemWidth={itemWidth}
            >
                {items.map(renderAdded)}
            </DashboardRow>)}
        </Flex>;
    }

    return <PageBody padding="16px 24px">
        <title>{site.title}</title>
        {!isMobile && <Flex align="center" justify="space-between" style={{ marginBottom: 16 }}>
            <Typography.Text strong style={{ fontSize: 18, lineHeight: 1.3 }}>Home</Typography.Text>
            {slider}
        </Flex>}
        {content}
    </PageBody>;
}
