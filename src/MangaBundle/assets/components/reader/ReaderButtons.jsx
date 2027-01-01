import Hint from "@CoreBundle/components/Hint";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { VerticalAlignTopOutlined } from "@ant-design/icons";
import { Button } from "antd";
import { useNavigate } from "react-router";
import React from "react";

// Without the focus after a click: the space bar would press the button again, instead of turning the page
const keepFocus = event => event.preventDefault();

/** @param {string} [label] for a button with only an icon */
export const BarButton = ({ label, ...props }) => <Hint title={label}><Button aria-label={label} onMouseDown={keepFocus} {...props}/></Hint>;

/** @returns {(id: number) => void} opens another part in the reader */
export function useOpenPart() {
    const navigate = useNavigate();
    const { paths } = useLibrary();
    // Back in the browser leads to the page before the reader, not through the parts that were read
    return id => navigate(paths.part(id), { replace: true });
}

/**
 * Opens the part before or after the one being read.
 *
 * @param {?{id: number, label: string}} other null: there is none
 * @param {string} name "Previous" or "Next"
 */
export function PartButton({ other, name, ...props }) {
    const openPart = useOpenPart();
    return <BarButton label={other ? `${name}: ${other.label}` : name} disabled={!other} onClick={() => openPart(other.id)} {...props}/>;
}

/** The round button over the pages, placed by the bar or the panel it is in (Reader.css) */
export const StartButton = ({ onClick }) => <BarButton
    className="manga-to-start"
    shape="circle"
    size="large"
    icon={<VerticalAlignTopOutlined/>}
    label="Back to the start"
    onClick={onClick}
/>;
