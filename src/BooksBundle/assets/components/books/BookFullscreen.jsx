import { FullscreenExitOutlined, FullscreenOutlined } from "@ant-design/icons";
import { Button } from "antd";
import React from "react";

const subscribe = onChange => {
    document.addEventListener('fullscreenchange', onChange);
    return () => document.removeEventListener('fullscreenchange', onChange);
};

/**
 * Shows the reader on the whole screen, without the bars of the browser, until it is left. Nothing where the browser
 * cannot do it: on an iPhone only videos can.
 */
export default function BookFullscreen() {
    const isFullscreen = React.useSyncExternalStore(subscribe, () => Boolean(document.fullscreenElement));

    // The other pages have no button to go back
    React.useEffect(() => () => {
        if (document.fullscreenElement) {
            document.exitFullscreen().catch(e => console.debug("Could not leave the full screen:", e));
        }
    }, []);

    if (!document.fullscreenEnabled) {
        return null;
    }

    const toggle = () => {
        // The whole page, not the reader alone: the drawers and the dialogs are outside of it
        const done = isFullscreen
            ? document.exitFullscreen()
            : document.documentElement.requestFullscreen({ navigationUI: 'hide' });
        done.catch(e => console.error("Could not change the full screen:", e));
    };
    const label = isFullscreen ? "Exit full screen" : "Full screen";

    return <Button
        icon={isFullscreen ? <FullscreenExitOutlined/> : <FullscreenOutlined/>}
        title={label}
        aria-label={label}
        onClick={toggle}
        // Without the focus after a click: the space bar would press it again, instead of turning the page
        onMouseDown={event => event.preventDefault()}
    />;
}
