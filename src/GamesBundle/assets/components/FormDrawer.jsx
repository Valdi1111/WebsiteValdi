import { Drawer, Flex } from "antd";
import React from "react";

/** The antd Modal keeps its last content during the close animation, the antd Drawer does not: the forms reset on close */
const KeptOnClose = React.memo(({ children }) => children, (_, next) => !next.open);

/**
 * Drawer of the long forms of the games pages (accounts, imports, missing pulls, share), closed from the right like the
 * settings and the status of a profile. The other props are the ones of the antd Drawer.
 *
 * @param {React.ReactNode} [footer] the buttons, always visible at the bottom
 */
export default function FormDrawer({ open, footer, ...props }) {
    return (
        <Drawer
            open={open}
            size={640}
            closable={{ placement: "end" }}
            destroyOnHidden
            footer={footer && <Flex justify="end" wrap gap={8}>{footer}</Flex>}
            drawerRender={(panel) => <KeptOnClose open={open}>{panel}</KeptOnClose>}
            {...props}
        />
    );
}
