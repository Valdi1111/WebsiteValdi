import Hint from "@CoreBundle/components/Hint";
import { FullscreenExitOutlined, FullscreenOutlined } from "@ant-design/icons";
import { Button } from "antd";
import React from "react";

const subscribe = onChange => {
    document.addEventListener('fullscreenchange', onChange);
    return () => document.removeEventListener('fullscreenchange', onChange);
};

/** Enters the full screen, or leaves it. Nothing where the browser cannot do it. */
export function toggleFullscreen() {
    if (!document.fullscreenEnabled) {
        return;
    }
    // The whole page, not the reader alone: the drawers and the dialogs are outside of it
    const done = document.fullscreenElement
        ? document.exitFullscreen()
        : document.documentElement.requestFullscreen({ navigationUI: 'hide' });
    done.catch(e => console.error("Could not change the full screen:", e));
}

/**
 * Shows the reader on the whole screen, without the bars of the browser, until it is left (BookLayout ends it).
 * Nothing where the browser cannot do it: on an iPhone only videos can.
 *
 * @param {import("antd").ButtonProps} props how the button looks
 */
export default function BookFullscreen(props) {
    const isFullscreen = React.useSyncExternalStore(subscribe, () => Boolean(document.fullscreenElement));

    if (!document.fullscreenEnabled) {
        return null;
    }

    const label = isFullscreen ? "Exit full screen" : "Full screen";

    return <Hint title={label}><Button
        icon={isFullscreen ? <FullscreenExitOutlined/> : <FullscreenOutlined/>}
        aria-label={label}
        onClick={toggleFullscreen}
        // Without the focus after a click: the space bar would press it again, instead of turning the page
        onMouseDown={event => event.preventDefault()}
        {...props}
    /></Hint>;
}
