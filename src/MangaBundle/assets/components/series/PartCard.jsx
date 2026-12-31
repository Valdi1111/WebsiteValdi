import CoverCard from "@MangaBundle/components/CoverCard";
import PartError from "@MangaBundle/components/series/PartError";
import partMenu from "@MangaBundle/components/series/partMenu";
import { useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import { formatCount } from "@CoreBundle/format-utils";
import { isMissing, isReadable, readingState } from "@MangaBundle/utils/parts";
import { ReadOutlined } from "@ant-design/icons";
import React from "react";

/**
 * A volume or a chapter in the page of its series. The cover opens the reader, where the user left it.
 *
 * Memoized: selecting a part renders its card only.
 *
 * @param {Object} props
 * @param {Object} props.part Part
 * @param {boolean} props.repeated another part of the same folder has the same label: the name of the file tells them apart
 * @param {import("@MangaBundle/components/series/partMenu").PartActions} props.actions must be stable, as the next one
 * @param {(id: number, options: {range: boolean}) => void} props.onSelect
 * @param {boolean} props.selecting
 * @param {boolean} props.selected
 */
function PartCard({ part, repeated, actions, onSelect, selecting, selected }) {
    const { paths } = useLibrary();
    const { id, label, path, folder, error, page_count: count, counted, progress } = part;
    const read = Boolean(progress?.finished);
    const missing = isMissing(part);
    const readable = isReadable(part);
    // With the extension: a folder and an archive can have the same name
    const place = repeated ? path : folder;
    const { text, problem } = readingState(part);

    // A card cuts its lines, and the names often differ only at their end
    const placeStyle = repeated ? { whiteSpace: 'normal', overflowWrap: 'anywhere' } : undefined;

    return <CoverCard
        to={readable ? paths.part(id) : null}
        // Without a page that can be read there is only the cover an admin chose
        coverUrl={error && part.cover_source === 'page' ? null : part.cover_url}
        title={label}
        hint={path || undefined}
        subtitle={<>{problem || (progress && !read) ? text : formatCount(count, 'page')}{!counted && <><br/>not counted</>}{place && <><br/><span style={placeStyle}>{place}</span></>}</>}
        fraction={progress ? progress.page / Math.max(count, 1) : 0}
        read={read}
        missing={missing}
        icon={readable ? <ReadOutlined/> : null}
        menu={partMenu(part, actions)}
        selecting={selecting}
        selected={selected}
        onSelect={range => onSelect(id, { range })}
    >
        {error && !missing && <PartError part={part} admin={actions.admin}/>}
    </CoverCard>;
}

export default React.memo(PartCard);
