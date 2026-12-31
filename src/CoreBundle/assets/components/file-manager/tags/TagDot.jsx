import { theme as antdTheme } from "antd";
import React from "react";
import "./FileTags.css";

/**
 * @param {string} color of a tag
 * @param {number} [size] px
 */
export default function TagDot({ color, size }) {
    const { token } = antdTheme.useToken();
    return <span className="fm-tag-dot" style={{ background: token[`${color}6`], width: size, height: size }}/>;
}
