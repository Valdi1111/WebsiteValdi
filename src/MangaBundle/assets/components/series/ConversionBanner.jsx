import OperationBanner from "@MangaBundle/components/shared/OperationBanner";
import React from "react";

/**
 * The conversion of .cbr files
 *
 * @param {Object} conversion Conversion
 * @param {() => void} onDismiss
 */
export default function ConversionBanner({ conversion, onDismiss }) {
    return <OperationBanner operation={conversion} label="Conversion to CBZ" running="Converting the files..." noun="Files" onDismiss={onDismiss}/>;
}
