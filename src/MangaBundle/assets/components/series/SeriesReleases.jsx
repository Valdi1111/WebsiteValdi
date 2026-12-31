import formatReleaseDate from "@BooksBundle/components/library/shelves/releaseDate";
import { NewVolumes, NextVolume } from "@BooksBundle/components/library/shelves/ShelfNewVolumes";
import { Typography } from "antd";
import React from "react";

/** MangaBaka asks for a visible credit */
const mangaBaka = ({ mangabaka_id: id }) => ({ name: 'MangaBaka', url: `https://mangabaka.org/${id ?? ''}` });

/**
 * "2 new, 1 skipped": the volumes of the series that came out after the last one of the library, and the ones before it that
 * the library does not have, as on the shelves of the books
 *
 * @param {Object} series Series or SeriesDetail. Only the second one has the link to MangaBaka
 */
export const SeriesNewVolumes = ({ series: { new_volumes: volumes, skipped_volumes: skipped, releases } }) => (
    <NewVolumes volumes={volumes} skipped={skipped} source={releases && mangaBaka(releases)}/>
);

/**
 * "Next: …": the first volume to come
 *
 * @param {Object} releases of SeriesDetail
 */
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
