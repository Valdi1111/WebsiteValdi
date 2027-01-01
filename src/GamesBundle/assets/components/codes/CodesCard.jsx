import Hint from "@CoreBundle/components/Hint";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { ReloadOutlined } from "@ant-design/icons";
import { Button, Card, Empty } from "antd";
import React from "react";

/**
 * Card of the codes page whose content can be read again: from its header, or with Retry when it could not be read.
 *
 * @param {Object} props also the ones of Card
 * @param {string} props.reloadLabel
 * @param {boolean} props.reloading shown by the button only
 * @param {() => void} props.onReload
 * @param {string|null} [props.error] shown in place of the content
 * @param {React.ReactNode} props.children
 */
export default function CodesCard({ reloadLabel, reloading, onReload, error = null, children, ...props }) {
    const isMobile = useIsMobile();

    return (
        <Card
            size={isMobile ? "small" : undefined}
            extra={!error && (
                <Hint title={reloadLabel}>
                    <Button type="text" icon={<ReloadOutlined />} loading={reloading} onClick={onReload} aria-label={reloadLabel} />
                </Hint>
            )}
            {...props}
        >
            {error ? (
                <Empty image={Empty.PRESENTED_IMAGE_SIMPLE} description={error}>
                    <Button icon={<ReloadOutlined />} loading={reloading} onClick={onReload}>
                        Retry
                    </Button>
                </Empty>
            ) : children}
        </Card>
    );
}
