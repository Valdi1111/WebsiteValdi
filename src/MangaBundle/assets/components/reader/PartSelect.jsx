import { useOpenPart } from "@MangaBundle/components/reader/ReaderButtons";
import partOptions from "@MangaBundle/utils/partOptions";
import { Select } from "antd";
import React from "react";

/** A selector keeps the focus after a choice or Escape, and with it the arrows and the space bar, which are for the pages */
const leaveSelector = () => document.activeElement?.blur();

export const Selector = ({ onSelect, ...props }) => <Select
    showSearch={{ optionFilterProp: 'label' }}
    style={{ flex: 1, minWidth: 0 }}
    onSelect={value => {
        leaveSelector();
        onSelect(value);
    }}
    onKeyDown={event => event.key === 'Escape' && leaveSelector()}
    {...props}
/>;

/**
 * The parts of the series being read: a choice opens another one.
 *
 * @param {Object} props the other ones are of Select
 * @param {number} props.partId the part of the address
 * @param {?Object[]} props.parts this one and the next two from useSeriesParts()
 * @param {boolean} props.loading
 * @param {() => void} props.load
 */
export default function PartSelect({ partId, parts, loading, load, ...props }) {
    const openPart = useOpenPart();
    const options = React.useMemo(() => partOptions(parts ?? []), [parts]);

    return <Selector
        aria-label="Volume or chapter"
        loading={loading}
        value={partId}
        options={options}
        notFoundContent={parts ? undefined : loading ? 'Loading...' : 'The list could not be loaded'}
        onOpenChange={open => open && load()}
        onSelect={openPart}
        {...props}
    />;
}
