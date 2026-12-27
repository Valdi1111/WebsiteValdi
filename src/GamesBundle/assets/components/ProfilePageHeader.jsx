import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { ArrowLeftOutlined } from "@ant-design/icons";
import { Breadcrumb, Button, Typography } from "antd";
import React from "react";

const { Text, Title } = Typography;

/**
 * Fixed header of a page of a game profile (pulls, diary, codes), above the PageBody: the path, the title and the
 * controls, with the Back button after them.
 *
 * On a phone the path is not shown: it took up to three lines, and the Back button leads to the same page.
 *
 * @param {Object[]} breadcrumb items of the antd Breadcrumb
 * @param {React.ReactNode} [title] nothing when a control already names what is shown
 * @param {React.ReactNode} [subtitle]
 * @param {() => void} onBack
 * @param {React.ReactNode} [children] the controls: on a phone they take their own row
 */
export default function ProfilePageHeader({ breadcrumb, title, subtitle, onBack, children }) {
    const isMobile = useIsMobile();

    return <div
        style={{
            padding: isMobile ? 8 : "20px 24px 16px 24px",
            borderBottom: "1px solid rgba(5, 5, 5, 0.06)",
            flexShrink: 0,
        }}
    >
        {!isMobile && <Breadcrumb style={{ marginBottom: 12 }} items={breadcrumb}/>}

        <div
            style={{
                display: "flex",
                justifyContent: "space-between",
                alignItems: "center",
                flexWrap: children ? "wrap" : "nowrap",
                gap: isMobile ? 8 : 16,
            }}
        >
            {title && <div style={{ minWidth: 0 }}>
                <Title level={isMobile ? 5 : 3} style={{ margin: 0 }}>{title}</Title>
                <Text type="secondary" style={{ fontSize: isMobile ? 12 : 14 }}>{subtitle}</Text>
            </div>}

            <div
                style={{
                    display: "flex",
                    alignItems: "center",
                    flexWrap: "wrap",
                    gap: 8,
                    width: isMobile && children ? "100%" : "auto",
                }}
            >
                {children}
                <Button icon={<ArrowLeftOutlined/>} aria-label="Back" onClick={onBack} style={{ flexShrink: 0 }}>
                    {!isMobile && "Back"}
                </Button>
            </div>
        </div>
    </div>;
}
