import { Tooltip } from "antd";
import React from "react";

/**
 * The tooltip of a button, instead of its `title`: the box of the browser looks different and comes late. The button keeps
 * its `aria-label`.
 *
 * Where there is no mouse there is none: the tap that presses the button would open it, and it would stay.
 *
 * @param {Object} props also the ones of Tooltip
 * @param {React.ReactNode} props.title null for none, for example while the button shows a menu or a panel
 * @param {React.ReactElement} props.children the button, or the Dropdown or Popover around it
 */
export default function Hint({ title, children, ...props }) {
    return <Tooltip title={window.matchMedia('(hover: none)').matches ? null : title} {...props}>{children}</Tooltip>;
}
