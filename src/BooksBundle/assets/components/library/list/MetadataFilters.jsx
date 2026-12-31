import { FilterField } from "@BooksBundle/components/library/list/ListFilters";
import { splitNames } from "@CoreBundle/components/metadata/metadataFilters";
import { Select } from "antd";
import React from "react";

/** The ones with long names have a row of their own */
const WIDE = ['genre', 'author'];

/**
 * The filters by the metadata of the series, in the panel of ListControls: of the books and of the manga.
 *
 * @param {Object} props
 * @param {{name: string, label: string, value: string, options: {value: string, label: string}[]}[]} props.fields filterFields()
 * @param {(name: string, value: string) => void} props.onChange with '' to remove the filter
 */
export default function MetadataFilters({ fields, onChange }) {
    return <div style={{ display: 'grid', gridTemplateColumns: 'repeat(2, minmax(0, 1fr))', gap: '12px 8px' }}>
        {fields.map(({ name, label, value, options }) => <div key={name} style={WIDE.includes(name) ? { gridColumn: '1 / -1' } : null}>
            <FilterField label={label}>
                <Select
                    {...(name === 'genre'
                        ? { mode: 'multiple', value: splitNames(value), onChange: genres => onChange(name, genres.join(',')) }
                        : { value: value || undefined, onChange: chosen => onChange(name, chosen ?? '') })}
                    style={{ width: '100%' }}
                    allowClear
                    showSearch={WIDE.includes(name)}
                    placeholder="Any"
                    options={options}
                    aria-label={label}
                />
            </FilterField>
        </div>)}
    </div>;
}
