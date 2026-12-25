import FileManager from "@CoreBundle/components/file-manager/FileManager";
import { WarningOutlined } from "@ant-design/icons";
import { Button, Flex, Result, Segmented } from "antd";
import React from "react";

/**
 * A folder of the server with its own file manager.
 *
 * @typedef {Object} FileManagerRootItem
 * @property {string} key what the page calls it, also in its own URL: never a path
 * @property {string} label
 * @property {React.ReactNode} [icon]
 * @property {string} apiUrl the file manager routes of this root
 * @property {string} address the page of this root, see FileManager
 * @property {boolean} [available] false when its folder cannot be reached right now (an unmounted disk)
 */

/**
 * A FileManager for each of several roots, one at a time, with a selector above it (no selector for a single root).
 *
 * The page holds the choice (usually in its URL) and gives it back as `activeKey`; an unknown key shows the first
 * root. A root that is not available can still be chosen: a message takes the place of its file manager.
 *
 * The key of the FileManager is the root: another root is another file manager, mounted from scratch, so that its
 * folder, its selection and its clipboard never pass from one root to the other (nothing is moved between roots).
 *
 * @param {FileManagerRootItem[]} roots
 * @param {?string} activeKey
 * @param {(key: string) => void} onChange
 * @param {() => void} [onRetry] checks again whether the roots are available
 * @param {boolean} [retrying]
 * @param {boolean} [readOnly] see FileManager
 */
export default function FileManagerRoots({ roots, activeKey, onChange, onRetry, retrying = false, readOnly = false }) {
    const active = roots.find(root => root.key === activeKey) ?? roots[0];
    if (!active) {
        return null;
    }

    return (
        <Flex vertical style={{ width: "100%", height: "100%", minWidth: 0 }}>
            {roots.length > 1 && (
                // Scrolls sideways when the labels do not fit (a phone)
                <div style={{ flexShrink: 0, padding: "8px 8px 0", overflowX: "auto" }}>
                    <Segmented
                        aria-label="Folder to browse"
                        value={active.key}
                        onChange={onChange}
                        options={roots.map(root => ({
                            value: root.key,
                            label: root.label,
                            icon: root.available === false ? <WarningOutlined /> : root.icon,
                        }))}
                    />
                </div>
            )}
            <div style={{ flex: 1, minHeight: 0, display: "flex" }}>
                {active.available === false ? (
                    <Result
                        status="warning"
                        style={{ margin: "auto" }}
                        title={`${active.label}: folder not reachable`}
                        subTitle="It does not exist or cannot be read right now: is its disk mounted?"
                        extra={onRetry && <Button onClick={onRetry} loading={retrying}>Try again</Button>}
                    />
                ) : (
                    <FileManager key={active.key} apiUrl={active.apiUrl} address={active.address} readOnly={readOnly} />
                )}
            </div>
        </Flex>
    );
}
