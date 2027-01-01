import Hint from "@CoreBundle/components/Hint";
import { useLibraries, useLibrary } from "@CoreBundle/components/libraries/LibrariesContext";
import useManageLibrariesItem from "@CoreBundle/components/libraries/useManageLibrariesItem";
import { DatabaseOutlined, DownOutlined } from "@ant-design/icons";
import { Button, Dropdown, Grid, Typography } from "antd";
import React from "react";
import { useLocation, useNavigate } from "react-router";

/**
 * The library selector of the navbar, shown when there is more than one library. It leads to the same page of the
 * other library (LibrariesSite.samePageIn), and reads the list again when it opens, for the counts and the libraries
 * added meanwhile. Phones have room for its icon only, next to the pages of the navbar.
 */
export default function LibrarySelector() {
    const { site, libraries, reload } = useLibraries();
    const { libraryId } = useLibrary();
    const { pathname } = useLocation();
    const navigate = useNavigate();
    const isMobile = Grid.useBreakpoint().sm === false;
    const manageItem = useManageLibrariesItem();
    const [open, setOpen] = React.useState(false);

    if (!libraries || libraries.length < 2) {
        return null;
    }
    const name = libraries.find(library => library.id === libraryId)?.name ?? '';

    return <Hint title={open ? null : name} placement="bottom"><Dropdown
        trigger={['click']}
        placement="bottomRight"
        onOpenChange={next => {
            setOpen(next);
            if (next) {
                reload();
            }
        }}
        menu={{
            selectable: true,
            selectedKeys: [`library-${libraryId}`],
            // Many libraries, or long names, on a small screen
            style: { maxHeight: '70vh', maxWidth: '90vw', overflowY: 'auto' },
            items: [
                // Not the bare ids: the navbar has items with such keys, and the arrow keys would mix the two menus
                ...libraries.map(library => ({
                    key: `library-${library.id}`,
                    label: <span>{library.name}</span>,
                    extra: site.count(library).toLocaleString(),
                    onClick: () => library.id !== libraryId && navigate(site.samePageIn(pathname, library.id)),
                })),
                ...(manageItem.length > 0 ? [{ type: 'divider' }, ...manageItem] : []),
            ],
        }}
    >
        <Button
            type="text"
            icon={<DatabaseOutlined/>}
            aria-label={`Library: ${name}`}
            style={{ marginInlineEnd: isMobile ? 4 : 12, ...(isMobile ? { paddingInline: 6 } : {}) }}
        >
            {!isMobile && <Typography.Text ellipsis style={{ maxWidth: 180 }}>{name}</Typography.Text>}
            <DownOutlined style={{ fontSize: 10 }}/>
        </Button>
    </Dropdown></Hint>;
}
