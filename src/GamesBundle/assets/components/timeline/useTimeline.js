import { errorDetail } from "@CoreBundle/api-utils";
import createBackendApi from "@GamesBundle/components/BackendApi";
import { App as AntdApp } from "antd";
import React from "react";

/** The server reads the sources once a day: a page left open reads the database again after this time (ms) */
const DATA_LIFETIME = 60 * 60 * 1000;

const CLOCK_INTERVAL = 60 * 1000;

/**
 * The timelines of the games of the user, and the current time, which moves on while the page is open.
 *
 * @returns {{ timelines: import("./timeline").GameTimeline[]|null, error: string|null, now: number }} timelines is null
 *          until the first answer
 */
export default function useTimeline() {
    const app = AntdApp.useApp();
    const api = React.useMemo(() => createBackendApi("/api", app), [app]);
    const [answer, setAnswer] = React.useState({ timelines: null, error: null });
    const [now, setNow] = React.useState(Date.now);

    React.useEffect(() => {
        let mounted = true;
        let loadedAt = 0;
        const refresh = () => {
            if (document.visibilityState !== "visible") {
                return;
            }
            setNow(Date.now());
            if (Date.now() - loadedAt < DATA_LIFETIME) {
                return;
            }
            loadedAt = Date.now();
            api.timeline().get().then(
                ({ data }) => mounted && setAnswer({ timelines: data, error: null }),
                (err) => {
                    loadedAt = 0;
                    mounted && setAnswer(({ timelines }) => ({ timelines, error: errorDetail(err) }));
                },
            );
        };
        refresh();
        const timer = setInterval(refresh, CLOCK_INTERVAL);
        document.addEventListener("visibilitychange", refresh);

        return () => {
            mounted = false;
            clearInterval(timer);
            document.removeEventListener("visibilitychange", refresh);
        };
    }, [api]);

    return { ...answer, now };
}
