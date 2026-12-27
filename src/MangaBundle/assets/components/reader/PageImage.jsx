import { Button, Flex, Spin, Typography } from "antd";
import React from "react";

/** An image that is taken away while it loads is not downloaded to the end */
const stopWhenRemoved = image => () => image.removeAttribute('src');

/**
 * A page of the part, in a box of its final size: nothing moves when the image comes.
 *
 * @param {number} page from 1
 * @param {string} src
 * @param {boolean} withImage false: only the empty box (usePageLoader)
 * @param {(page: number) => void} onSettled the image has loaded, or cannot be
 * @param {(page: number, size: {width: number, height: number}) => void} onSize the size of the image
 * @param {number} [top] where the box is, when the pages are placed one by one
 * @param {number} width of the box
 * @param {number} height
 */
function PageImage({ page, src, withImage, onSettled, onSize, top, width, height }) {
    const [status, setStatus] = React.useState('loading');

    let content = null;
    if (withImage && status === 'failed') {
        content = <Flex vertical gap="small">
            <Typography.Text type="secondary">Page {page} could not be loaded</Typography.Text>
            <Button onClick={() => setStatus('loading')}>Try again</Button>
        </Flex>;
    } else if (withImage) {
        content = <>
            {status === 'loading' && <div className="manga-page-spin"><Spin delay={300}/></div>}
            <img
                ref={stopWhenRemoved}
                src={src}
                alt={`Page ${page}`}
                draggable={false}
                onLoad={event => {
                    const { naturalWidth: width, naturalHeight: height } = event.currentTarget;
                    setStatus('loaded');
                    onSize(page, { width, height });
                    onSettled(page);
                }}
                onError={() => {
                    setStatus('failed');
                    onSettled(page);
                }}
            />
        </>;
    }

    return <div className="manga-page" data-page={page} style={{ top, width, height }}>{content}</div>;
}

export default React.memo(PageImage);
