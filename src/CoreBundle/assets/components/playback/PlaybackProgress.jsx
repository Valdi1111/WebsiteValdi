import { describePlayback, isWatched } from "@CoreBundle/components/playback/playback";
import { CheckCircleFilled } from "@ant-design/icons";
import { Progress, theme as antdTheme, Tooltip } from "antd";
import React from "react";

/**
 * A circle filled as far as the file was played, or a check once it was played to the end; the tooltip says it in words.
 *
 * @param {import("@CoreBundle/components/playback/playback").SavedPosition} saved
 * @param {string} type "video" or "audio"
 * @param {boolean} tooltip
 */
export default function PlaybackProgress({ saved, type, tooltip = true }) {
    const { token } = antdTheme.useToken();
    const label = describePlayback(saved, type);

    return <Tooltip title={tooltip ? label : null}>
        <span role="img" aria-label={label} style={{ display: "inline-flex", flexShrink: 0, fontSize: 16 }}>
            {isWatched(saved)
                ? <CheckCircleFilled style={{ color: token.colorSuccess }}/>
                : <Progress
                    type="circle"
                    size={16}
                    strokeWidth={18}
                    showInfo={false}
                    percent={(saved.position / saved.duration) * 100}
                />}
        </span>
    </Tooltip>;
}
