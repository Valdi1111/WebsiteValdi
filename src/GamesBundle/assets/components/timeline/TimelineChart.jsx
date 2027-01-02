import EntryDetail from "@GamesBundle/components/timeline/EntryDetail";
import FeaturedItems from "@GamesBundle/components/timeline/FeaturedItems";
import { buildAxis, KINDS, positionOn, stateOf } from "@GamesBundle/components/timeline/timeline";
import { Card, Popover, theme, Typography } from "antd";
import { DateTime } from "luxon";
import React from "react";

const ROW_HEIGHT = 30;
const NAME_PADDING = 8;
const ICON_SIZE = 20;
const SIDE_PADDING = 16;

/** Padding of PageBody, which the axis takes back: a sticky element stops inside it, and the bars would show above */
const PAGE_PADDING = 24;

/** The label of today moves to the side of its line away from a date nearer than this, and hides one on the line (%) */
const NEAR_TODAY = 6;
const ON_TODAY = 2.5;

/** Where the name of a bar starts to grow to the left, so that it stays in the chart (%) */
const NAME_TO_THE_LEFT_FROM = 50;

/**
 * The entries of a game on an axis of days: a bar per event or banner, with a line on the current time.
 *
 * @param {import("./timeline").TimelineEntry[]} entries
 * @param {number} now
 */
export default function TimelineChart({ entries, now }) {
    const { token } = theme.useToken();
    // Minute after minute the axis is the same: it changes with the day
    const day = DateTime.fromMillis(now).startOf("day").toMillis();
    const axis = React.useMemo(() => buildAxis(entries, day), [entries, day]);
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
            {Object.entries(KINDS).map(([kind, label]) => {
                const ofKind = entries.filter((entry) => entry.kind === kind);

                return ofKind.length > 0 && <div key={kind} style={{ position: "relative", paddingTop: 12 }}>
                    <Typography.Text strong style={{ paddingRight: 8, background: token.colorBgContainer }}>{label}</Typography.Text>
                    {ofKind.map((entry) => <Bar key={entry.id} entry={entry} axis={axis} now={now}/>)}
                </div>;
            })}
        </div>
    </Card>;
}

function Bar({ entry, axis, now }) {
    const { token } = theme.useToken();
    const { state, text } = stateOf(entry, now);
    const left = positionOn(axis, Date.parse(entry.start_at));
    const width = positionOn(axis, Date.parse(entry.end_at)) - left;
    const color = { soon: token.colorWarning, ended: token.colorBorder }[state] ?? (entry.kind === "event" ? token.colorPrimary : token.purple);

    // A name grows out of its bar up to the side of the chart (100cqw is the width of the row), then it is shortened
    const toTheLeft = left > NAME_TO_THE_LEFT_FROM;
    const space = `calc(${toTheLeft ? left + width : 100 - left}cqw - ${2 * NAME_PADDING + 2}px)`;

    // The bar has no border on the side where its name leaves it: the border would cross the name
    const nameRef = React.useRef(null);
    const [isOpen, setIsOpen] = React.useState(false);
    React.useLayoutEffect(() => {
        const name = nameRef.current;
        const bar = name.parentElement;
        const measure = () => setIsOpen(name.offsetWidth > bar.offsetWidth - 2 * NAME_PADDING - 2);
        const observer = new ResizeObserver(measure);
        observer.observe(bar);
        observer.observe(name);
        measure();

        return () => observer.disconnect();
    }, []);
    const openSide = toTheLeft ? "Left" : "Right";

    return <div style={{ position: "relative", height: ROW_HEIGHT, containerType: "inline-size" }}>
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
                    justifyContent: toTheLeft ? "flex-end" : "flex-start",
                    alignItems: "center",
                    padding: `0 ${NAME_PADDING}px`,
                    border: `1px solid ${color}`,
                    borderRadius: token.borderRadiusSM,
                    background: `color-mix(in srgb, ${color} ${state === "upcoming" ? 8 : 24}%, ${token.colorBgContainer})`,
                    color: state === "ended" ? token.colorTextSecondary : token.colorText,
                    borderStyle: state === "upcoming" ? "dashed" : "solid",
                    ...(isOpen && {
                        [`border${openSide}Color`]: "transparent",
                        [`borderTop${openSide}Radius`]: 0,
                        [`borderBottom${openSide}Radius`]: 0,
                    }),
                    font: "inherit",
                    fontSize: 13,
                    whiteSpace: "nowrap",
                    cursor: "pointer",
                }}
            >
                <span ref={nameRef} style={{ flexShrink: 0, maxWidth: space, display: "flex", alignItems: "center", gap: 6 }}>
                    <FeaturedItems entry={entry} size={ICON_SIZE}/>
                    <span style={{ overflow: "hidden", textOverflow: "ellipsis" }}>{entry.name}</span>
                    <span style={{ flexShrink: 0, color: token.colorTextSecondary, fontSize: 12 }}>{text}</span>
                </span>
            </button>
        </Popover>
    </div>;
}
