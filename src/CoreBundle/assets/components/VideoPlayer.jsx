import createFileManagerApi from "@CoreBundle/components/file-manager/FileManagerApi";
import { filePlayback } from "@CoreBundle/components/playback/playback";
import PlyrVideoComponent from "@CoreBundle/components/PlyrVideoComponent";
import { useSearchParams } from "react-router";
import { App, Flex } from "antd";
import React from "react";

/**
 * Video player: a page of its own for the video of a file manager in ?id=, with its position saved as in the file manager
 * @param {string} apiUrl the file manager routes of the server
 * @returns {JSX.Element}
 * @constructor
 */
export default function VideoPlayer({ apiUrl }) {
    const [searchParams, setSearchParams] = useSearchParams();
    const app = App.useApp();
    const id = searchParams.get('id');
    const { src, playback } = React.useMemo(() => {
        const api = createFileManagerApi(apiUrl, app);
        return { src: api.fmDirectUrl(id), playback: filePlayback(api, id) };
    }, [apiUrl, id]);

    return <Flex className="viewport-height" style={{ width: '100vw' }} vertical>
        <PlyrVideoComponent src={src} playback={playback}/>
    </Flex>;

}