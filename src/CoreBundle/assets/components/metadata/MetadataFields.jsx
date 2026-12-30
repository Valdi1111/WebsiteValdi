import LockableItem from "@CoreBundle/components/metadata/LockableItem";
import { readable } from "@CoreBundle/components/metadata/metadata";
import { Input, InputNumber, Select } from "antd";
import React from "react";

/** The states of MangaBaka */
const STATUSES = ['releasing', 'completed', 'hiatus', 'cancelled', 'upcoming', 'unknown'].map(value => ({ value, label: readable(value) }));

const NamesInput = props => <Select mode="tags" open={false} suffixIcon={null} tokenSeparators={[',']} placeholder="Type a name and press Enter" {...props}/>;

/**
 * The metadata of a series with their locks, in an EditDrawer that has LocksItem
 *
 * @param {Object} props
 * @param {string} [props.artistsLabel]
 */
export default function MetadataFields({ artistsLabel = 'Artists' }) {
    return <>
        <LockableItem label="Description" name="description">
            <Input.TextArea autoSize={{ minRows: 4, maxRows: 14 }}/>
        </LockableItem>
        <LockableItem label="Authors" name="authors"><NamesInput/></LockableItem>
        <LockableItem label={artistsLabel} name="artists"><NamesInput/></LockableItem>
        <LockableItem label="Genres" name="genres"><NamesInput/></LockableItem>
        <LockableItem label="Status" name="status">
            <Select allowClear options={STATUSES}/>
        </LockableItem>
        <LockableItem label="Year" name="year">
            <InputNumber min={1900} max={2100} precision={0} controls={false} style={{ width: '100%' }}/>
        </LockableItem>
    </>;
}
