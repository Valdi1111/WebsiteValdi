import { useFileManager } from "@CoreBundle/components/file-manager/FileManagerContext";
import { App, Input } from "antd";
import React from "react";

/**
 * "Copy link" of a file or a folder: its address goes to the clipboard, with a toast. Where the page cannot write the
 * clipboard (it is not served over HTTPS, or the browser refuses) the address is shown, already selected, to copy it by
 * hand.
 *
 * The link opens the folder, with the file highlighted and its preview open. It gives no access by itself: who opens
 * it logs in and needs the role of the site, as for any other page.
 *
 * @returns {(entry: import("@CoreBundle/components/file-manager/files/useFileActions").FileEntry) => void}
 */
export default function useCopyLink() {
    const { linkTo } = useFileManager();
    const { message, modal } = App.useApp();

    return React.useCallback(entry => {
        const link = linkTo(entry);
        const showLink = () => modal.info({
            title: 'Copy this link',
            icon: null,
            okText: 'Close',
            content: <Input
                readOnly
                autoFocus
                defaultValue={link}
                aria-label="Link"
                onFocus={event => event.target.select()}
            />,
        });

        if (!navigator.clipboard) {
            showLink();
            return;
        }
        navigator.clipboard.writeText(link).then(() => message.success('Link copied'), showLink);
    }, [linkTo, message, modal]);
}
