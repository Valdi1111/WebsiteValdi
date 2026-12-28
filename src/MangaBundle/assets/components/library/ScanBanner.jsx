import { formatCount } from "@CoreBundle/format-utils";
import OperationBanner from "@MangaBundle/components/shared/OperationBanner";
import { Tag } from "antd";
import React from "react";

/**
 * The scan of the library
 *
 * @param {Object} scan Scan
 * @param {() => void} onDismiss
 */
export default function ScanBanner({ scan, onDismiss }) {
    const { added, updated, missing } = scan;

    return <OperationBanner
        operation={scan}
        label="Scan"
        running="Reading the folders..."
        noun="Series"
        tags={Object.entries({ added, updated, missing }).map(([name, count]) => count > 0
            && <Tag key={name} style={{ margin: 0 }}>{formatCount(count, 'part')} {name}</Tag>)}
        onDismiss={onDismiss}
    />;
}
