import formatReleaseDate from "@BooksBundle/components/library/shelves/releaseDate";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { formatBytes, formatCount, formatDateFromIso } from "@CoreBundle/format-utils";
import PartError from "@MangaBundle/components/series/PartError";
import partMenu from "@MangaBundle/components/series/partMenu";
import { isMissing, isReadable, readingState } from "@MangaBundle/utils/parts";
import { CheckOutlined, DeleteOutlined, MoreOutlined } from "@ant-design/icons";
import { Button, Checkbox, Dropdown, Grid } from "antd";
import { Link } from "react-router";
import React from "react";
import "./PartList.css";

/** @returns {Object} style */
function columnsOf(compact, selecting, dated) {
    const columns = compact
        ? [selecting && '24px', 'minmax(0, 1fr)', 'auto', '28px']
        : ['24px', 'minmax(0, 3fr)', '80px', dated && '110px', '90px', '110px', 'minmax(120px, 1fr)', '28px'];
    return { gridTemplateColumns: columns.filter(Boolean).join(' ') };
}

/**
 * A row. Memoized: selecting a part renders its row only.
 *
 * @param {Object} props the ones of PartList, for one part
 * @param {boolean} props.compact no room for the columns: the pages, the size and the dates go below the name
 * @param {boolean} props.dated some parts have a release date
 */
const PartRow = React.memo(function PartRow({ part, actions, onSelect, selecting, selected, compact, dated }) {
    const { paths } = useLibrary();
    const { id, label, path, name, error, page_count: count, size, created, release_date: released, counted, progress } = part;
    const missing = isMissing(part);
    const { text, problem } = readingState(part);
    const file = path || name;
    // The end of a long name is cut
    const note = [!counted && 'not counted', file !== label && file].filter(Boolean).join(', ');
    const pages = count > 0 ? count.toLocaleString() : '';
    const menu = partMenu(part, actions);

    // While selecting, a click anywhere on the row is for the selection (the checkbox answers by itself)
    const selectInstead = event => {
        if (!event.target.closest('.ant-checkbox-wrapper')) {
            event.preventDefault();
            event.stopPropagation();
            onSelect(id, { range: event.shiftKey });
        }
    };

    return <li
        className={['manga-parts-row', missing && 'is-missing', selecting && 'is-selecting', selected && 'is-selected'].filter(Boolean).join(' ')}
        style={columnsOf(compact, selecting, dated)}
        onClickCapture={selecting ? selectInstead : undefined}
    >
        {(selecting || !compact) && <Checkbox
            checked={selected}
            onChange={event => onSelect(id, { range: event.nativeEvent.shiftKey })}
            aria-label={`Select ${label}`}
        />}
        <div className="manga-parts-name">
            {isReadable(part) ? <Link className="manga-parts-link" to={paths.part(id)}>{label}</Link> : label}
            {note && <div className="manga-parts-note" title={note}>{note}</div>}
            {compact && <div className="manga-parts-note">
                {[
                    count > 0 && formatCount(count, 'page'),
                    formatBytes(size),
                    released && `out on ${formatReleaseDate(released)}`,
                    `added on ${formatDateFromIso(created)}`,
                ].filter(Boolean).join(', ')}
            </div>}
            {error && !missing && <PartError part={part} admin={actions.admin}/>}
        </div>
        {!compact && <>
            <span>{pages}</span>
            {dated && <span>{released && formatReleaseDate(released)}</span>}
            <span>{formatBytes(size)}</span>
            <span>{formatDateFromIso(created)}</span>
        </>}
        <span className={['manga-parts-state', problem && 'is-problem', !problem && progress?.finished && 'is-read'].filter(Boolean).join(' ')}>
            {missing && <DeleteOutlined/>}{!problem && progress?.finished && <CheckOutlined/>} {text}
        </span>
        {menu ? <Dropdown menu={{ items: menu }} trigger={['click']} placement="bottomRight" destroyOnHidden>
            <Button className="manga-parts-menu" type="text" size="small" icon={<MoreOutlined/>} aria-label={`Actions on ${label}`}/>
        </Dropdown> : <span/>}
    </li>;
});

/**
 * The volumes and the chapters as a list, without their covers
 *
 * @param {Object} props
 * @param {Object[]} props.parts Part[]
 * @param {import("@MangaBundle/components/series/partMenu").PartActions} props.actions must be stable
 * @param {import("@CoreBundle/components/selection/useSelection").Selection} props.selection
 */
export default function PartList({ parts, actions, selection }) {
    const compact = Grid.useBreakpoint().lg === false;
    const dated = parts.some(part => part.release_date);

    return <>
        {!compact && <div className="manga-parts-row is-header" style={columnsOf(false, false, dated)} aria-hidden="true">
            <span/>
            <span>Name</span>
            <span>Pages</span>
            {dated && <span>Released</span>}
            <span>Size</span>
            <span>Added</span>
            <span>Reading</span>
        </div>}
        <ul className="manga-parts">
            {parts.map(part => <PartRow
                key={part.id}
                part={part}
                actions={actions}
                onSelect={selection.toggle}
                selecting={selection.selecting}
                selected={selection.keys.has(part.id)}
                compact={compact}
                dated={dated}
            />)}
        </ul>
    </>;
}
