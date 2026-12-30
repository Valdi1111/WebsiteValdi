import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { StepBackwardOutlined, StepForwardOutlined } from "@ant-design/icons";
import { Button, Flex, Typography } from "antd";
import { Link } from "react-router";
import React from "react";

const PLACE = { flex: '1 1 0', minWidth: 0 };
/** A part without a number has the name of its file, which can take several lines */
const TEXT = { height: '100%', minHeight: 40, whiteSpace: 'normal', overflowWrap: 'anywhere' };

/** @param {?string} to null: there is nothing to go to */
function EndButton({ to, replace, ...props }) {
    const button = <Button block size="large" style={TEXT} disabled={to === null} {...props}/>;
    return to === null ? <div style={PLACE}>{button}</div> : <Link to={to} replace={replace} style={PLACE}>{button}</Link>;
}

/**
 * After the last page: the next part, one tap away, the one before it and the series. On a phone the first two are side
 * by side, in the same places as in the bar at the bottom. The start of the part has its button over the pages
 * (StartButton).
 *
 * @param {Object} part PartDetail
 * @param {boolean} rtl the next part is on the left
 */
export default function PartEnd({ part, rtl }) {
    const { paths } = useLibrary();
    const isMobile = useIsMobile();

    const buttonOf = (name, other, props) => <EndButton
        key={name}
        to={other && paths.part(other.id)}
        replace
        aria-label={other ? `${name}: ${other.label}` : name}
        {...props}
    >
        {!other ? name : isMobile ? other.label : `${name}: ${other.label}`}
    </EndButton>;
    const back = { icon: <StepBackwardOutlined/> };
    const forward = { icon: <StepForwardOutlined/>, iconPlacement: 'end' };
    const next = icon => buttonOf('Next', part.next, { type: 'primary', ...icon });
    const previous = icon => buttonOf('Previous', part.previous, icon);

    return <Flex vertical gap="small" style={{ boxSizing: 'border-box', width: 'min(100%, 368px)', padding: 24, textAlign: 'center' }}>
        <Typography.Title level={4} style={{ margin: '0 0 16px' }}>End of {part.label}</Typography.Title>
        {isMobile
            ? <Flex gap="small">{rtl ? [next(back), previous(forward)] : [previous(back), next(forward)]}</Flex>
            : [next(), previous()]}
        <EndButton to={paths.series(part.series.id)} type="text">Back to the series</EndButton>
    </Flex>;
}
