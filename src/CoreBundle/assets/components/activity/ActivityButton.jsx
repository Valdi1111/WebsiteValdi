import { hasTrouble, isActive } from "@CoreBundle/components/activity/activities";
import ActivityPanel from "@CoreBundle/components/activity/ActivityPanel";
import { ActivityContext } from "@CoreBundle/components/activity/ActivityProvider";
import useIsMobile from "@CoreBundle/components/layout/useIsMobile";
import { LoadingOutlined, ThunderboltOutlined } from "@ant-design/icons";
import { Badge, Button, Popover, theme as antdTheme, Tooltip } from "antd";
import React from "react";

/**
 * The operations of the worker in the header, for the admins of a site that has them (ActivityProvider): with an
 * arc that turns around the icon while one waits or runs, and a red dot when one went wrong since the panel was opened
 * last in this browser. A click opens the panel.
 */
export default function ActivityButton() {
    const activity = React.useContext(ActivityContext);
    return activity && <SiteActivityButton {...activity}/>;
}

function SiteActivityButton({ site, activities, refresh }) {
    const { token: { colorPrimary } } = antdTheme.useToken();
    const isMobile = useIsMobile();
    const [open, setOpen] = React.useState(false);
    const count = activities?.filter(isActive).length ?? 0;

    // The ids of the ones that went wrong, and of the ones that were in the panel when it was open
    const storageKey = `activity.seen.${site}`;
    const [seen, setSeen] = React.useState(() => localStorage.getItem(storageKey) ?? '');
    const troubles = activities && activities.filter(hasTrouble).map(({ id }) => id).join(' ');
    React.useEffect(() => {
        if (open && troubles !== null && troubles !== seen) {
            localStorage.setItem(storageKey, troubles);
            setSeen(troubles);
        }
    }, [open, troubles, seen, storageKey]);
    const isNew = !open && Boolean(troubles) && troubles.split(' ').some(id => !seen.split(' ').includes(id));

    const onOpenChange = next => {
        setOpen(next);
        if (next) {
            refresh();
        }
    };
    const label = ['Activity', count > 0 && `${count} in progress`, isNew && 'something went wrong'].filter(Boolean).join(', ');

    // Without a mouse the tap that opens the panel would show it too
    const hint = open || window.matchMedia('(hover: none)').matches ? null : label;

    return <Tooltip title={hint} placement="bottom"><Popover
        trigger="click"
        // On a phone it takes the whole width: only the centered placement is moved back inside the screen
        placement={isMobile ? 'bottom' : 'bottomRight'}
        // In the header, after the button: the Tab key goes into it. At the end of the page it would come after the list
        getPopupContainer={button => button.parentElement}
        open={open}
        onOpenChange={onOpenChange}
        // Opened again it starts from the list
        destroyOnHidden
        content={<div style={{ width: isMobile ? 'calc(100vw - 24px)' : 340, maxHeight: '60vh', overflowY: 'auto' }}>
            <ActivityPanel site={site} onClose={() => setOpen(false)}/>
        </div>}
    >
        <Button
            type="text"
            icon={<>
                <Badge dot={isNew}><ThunderboltOutlined style={{ fontSize: 16, color: count > 0 ? colorPrimary : undefined }}/></Badge>
                {count > 0 && <LoadingOutlined style={{ position: 'absolute', inset: 1, fontSize: 28, color: colorPrimary }}/>}
            </>}
            aria-label={label}
            style={{ flexShrink: 0, marginInlineEnd: isMobile ? 4 : 12 }}
        />
    </Popover></Tooltip>;
}
