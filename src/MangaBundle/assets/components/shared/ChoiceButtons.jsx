import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { Segmented } from "antd";
import React from "react";

/**
 * A choice of a form as buttons side by side
 *
 * @param {Object} props the ones of Segmented. Without a value it would show the first one as chosen
 */
export default function ChoiceButtons(props) {
    const isMobile = useIsMobile();

    // On a phone each one is as wide as its text, for four of them to fit
    return <Segmented block={!isMobile} styles={isMobile ? { label: { paddingInline: 5 } } : undefined} {...props}/>;
}
