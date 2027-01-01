import { buildAxis, KINDS, positionOn, stateOf } from "@GamesBundle/components/timeline/timeline";
import TimelineHeading from "@GamesBundle/components/timeline/TimelineHeading";
import { Card, Flex, Popover, theme, Typography } from "antd";
import { DateTime } from "luxon";
import React from "react";

const ROW_HEIGHT = 30;
const SIDE_PADDING = 16;

/** Padding of PageBody, which the axis takes back: a sticky element stops inside it, and the bars would show above */
const PAGE_PADDING = 24;

/** The label of today moves to the side of its line away from a date nearer than this, and hides one on the line (%) */
const NEAR_TODAY = 6;
const ON_TODAY = 2.5;

/** Where the name of a bar starts to grow to the left, so that it stays in the chart (%) */
const NAME_TO_THE_LEFT_FROM = 50;

/**
 * The timelines on a common axis of days: a bar per event or banner, with a line on the current time.
 *
 * @param {import("./timeline").GameTimeline[]} timelines
 * @param {number} now
 */
export default function TimelineChart({ timelines, now }) {
    const { token } = theme.useToken();
    // Minute after minute the axis is the same: it changes with the day
    const day = DateTime.fromMillis(now).startOf("day").toMillis();
    const axis = React.useMemo(() => buildAxis(timelines.flatMap(({ entries }) => entries), day), [timelines, day]);
    const today = positionOn(axis, now);
    const near = axis.ticks.find(({ position }) => Math.abs(position - today) < NEAR_TODAY && Math.abs(position - today) > ON_TODAY);
    const todayShift = near ? (near.position > today ? "-100%" : "0") : "-50%";

    return <Card size="small" styles={{ body: { padding: 0 } }}>
        <div style={{
            position: "sticky",
            top: -PAGE_PADDING,
            zIndex: 2,
            padding: `0 ${SIDE_PADDING}px`,
            background: token.colorBgContainer,
            borderBottom: `1px solid ${token.colorBorderSecondary}`,
            borderRadius: `${token.borderRadiusLG}px ${token.borderRadiusLG}px 0 0`,
        }}>
            <div style={{ position: "relative", height: 32, fontSize: 12, lineHeight: "32px" }}>
                {axis.ticks.filter(({ position }) => Math.abs(position - today) > ON_TODAY).map(({ at, position, label }) => (
                    <span key={at} style={{ position: "absolute", left: `${position}%`, transform: "translateX(-50%)", whiteSpace: "nowrap", color: token.colorTextSecondary }}>{label}</span>
                ))}
                <span style={{ position: "absolute", left: `${today}%`, transform: `translateX(${todayShift})`, color: token.colorError, fontWeight: 600 }}>Today</span>
            </div>
        </div>
        <div style={{ position: "relative", padding: `0 ${SIDE_PADDING}px 8px` }}>
            <div aria-hidden style={{ position: "absolute", inset: `0 ${SIDE_PADDING}px` }}>
                {axis.ticks.map(({ at, position }) => (
                    <div key={at} style={{ position: "absolute", top: 0, bottom: 0, left: `${position}%`, borderLeft: `1px solid ${token.colorBorderSecondary}` }}/>
                ))}
                <div style={{ position: "absolute", top: 0, bottom: 0, left: `${today}%`, borderLeft: `2px solid ${token.colorError}` }}/>
            </div>
            {timelines.map((timeline) => (
                // The heading stays below the axis when the page scrolls to it
                <section key={timeline.key} id={timeline.key} style={{ position: "relative", paddingTop: 12, scrollMarginTop: 32 }}>
                    <div style={{ width: "fit-content", paddingRight: 8, background: token.colorBgContainer }}>
                        <TimelineHeading timeline={timeline} timelines={timelines}/>
                    </div>
                    {Object.entries(KINDS).map(([kind, label]) => {
                        const entries = timeline.entries.filter((entry) => entry.kind === kind);

                        return entries.length > 0 && <React.Fragment key={kind}>
                            <Typography.Text type="secondary" style={{ fontSize: 12, background: token.colorBgContainer }}>{label}</Typography.Text>
                            {entries.map((entry) => <Bar key={entry.id} entry={entry} axis={axis} now={now}/>)}
                        </React.Fragment>;
                    })}
                </section>
            ))}
        </div>
    </Card>;
}

function Bar({ entry, axis, now }) {
    const { token } = theme.useToken();
    const { state, text } = stateOf(entry, now);
    const left = positionOn(axis, Date.parse(entry.start_at));
    const width = positionOn(axis, Date.parse(entry.end_at)) - left;
    const color = { soon: token.colorWarning, ended: token.colorBorder }[state] ?? (entry.kind === "event" ? token.colorPrimary : token.purple);

    // A name longer than half of the chart must not make the page scroll sideways
    return <div style={{ position: "relative", height: ROW_HEIGHT, overflow: "clip" }}>
        <Popover trigger="click" content={<EntryDetail entry={entry} text={text}/>}>
            <button
                type="button"
                style={{
                    position: "absolute",
                    top: 2,
                    bottom: 2,
                    left: `${left}%`,
                    width: `${width}%`,
                    display: "flex",
                    justifyContent: left > NAME_TO_THE_LEFT_FROM ? "flex-end" : "flex-start",
                    alignItems: "center",
                    padding: "0 8px",
                    border: `1px solid ${color}`,
                    borderRadius: token.borderRadiusSM,
                    background: `color-mix(in srgb, ${color} ${state === "upcoming" ? 8 : 24}%, ${token.colorBgContainer})`,
                    color: state === "ended" ? token.colorTextSecondary : token.colorText,
                    borderStyle: state === "upcoming" ? "dashed" : "solid",
                    font: "inherit",
                    fontSize: 13,
                    whiteSpace: "nowrap",
                    cursor: "pointer",
                }}
            >
                <span>{entry.name} <span style={{ color: token.colorTextSecondary, fontSize: 12 }}>{text}</span></span>
            </button>
        </Popover>
    </div>;
}

function EntryDetail({ entry, text }) {
    const format = (iso) => DateTime.fromISO(iso).setLocale("en").toFormat("ccc d LLL, HH:mm");

    return <Flex vertical gap={4} style={{ maxWidth: 320 }}>
        {entry.image_url && <img src={entry.image_url} alt="" referrerPolicy="no-referrer" style={{ maxWidth: "100%", maxHeight: 160, objectFit: "contain" }}/>}
        <Typography.Text strong>{entry.name}</Typography.Text>
        {entry.label && <Typography.Text>{entry.label}</Typography.Text>}
        <Typography.Text type="secondary">{format(entry.start_at)} – {format(entry.end_at)}</Typography.Text>
        <Typography.Text>{text}</Typography.Text>
    </Flex>;
}
