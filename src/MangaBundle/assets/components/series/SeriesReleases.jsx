import formatReleaseDate from "@BooksBundle/components/library/shelves/releaseDate";
import { NewVolumes, NextVolume } from "@BooksBundle/components/library/shelves/ShelfNewVolumes";
import { Typography } from "antd";
import React from "react";

/** MangaBaka asks for a visible credit */
const mangaBaka = ({ mangabaka_id: id }) => ({ name: 'MangaBaka', url: `https://mangabaka.org/${id ?? ''}` });

/**
 * "2 new" and "Next: …": the volumes of the series that came out after the last one of the library, and the first one to
 * come, as on the shelves of the books
 *
 * @param {Object} releases of SeriesDetail
 */
export const SeriesNewVolumes = ({ releases }) => <NewVolumes volumes={releases.new_volumes} source={mangaBaka(releases)}/>;
export const SeriesNextVolume = ({ releases }) => <NextVolume volumes={releases.upcoming_volumes} source={mangaBaka(releases)}/>;

/**
 * The last volume MangaBaka knows, with its date: some publishers are missing there, or were never updated, so that no
 * new volume can also mean old data.
 *
 * @param {Object} releases of SeriesDetail
 */
export function LastKnownVolume({ releases }) {
    const { last_volume: last, checked } = releases;
    const { name, url } = mangaBaka(releases);
    return <Typography.Text type="secondary" style={{ fontSize: 12 }}>
        {last ? `Last known in English: ${last.title}, ${formatReleaseDate(last.date)}` : 'No data on the volumes in English'}
        {' '}(<a href={url} target="_blank" rel="noreferrer">{name}</a>, read on {formatReleaseDate(checked.slice(0, 10))})
    </Typography.Text>;
}
