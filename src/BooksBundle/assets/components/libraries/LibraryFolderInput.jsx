import { useBackendApi } from "@BooksBundle/components/BackendApiContext";
import { AutoComplete, Flex, Typography } from "antd";
import React from "react";

const { Text } = Typography;

/** How long to wait after the last key before asking the server for the folders of what is typed */
const TYPING_MS = 250;

/** "/media//disk/" → "/media/disk" */
const clean = path => `/${path.split('/').filter(Boolean).join('/')}`;

/**
 * Mark in front of the values of the options. The list highlights by itself the first option that starts with the text,
 * which the folders inside the chosen one do: Enter would then choose that one instead of adding the library.
 */
const OPTION = ':';

const nameOf = path => path.slice(path.lastIndexOf('/') + 1);

/**
 * What the text of the field asks for: the folder whose folders are listed, and the start of a name to look for in it.
 * "/media/disk" looks for "disk" in /media, "/media/disk/" lists the folders of /media/disk.
 *
 * @param {string} text
 * @returns {{parent: string, name: string}}
 */
function parse(text) {
    const slash = text.lastIndexOf('/');
    return { parent: clean(text.slice(0, slash + 1)), name: text.slice(slash + 1).trim().toLowerCase() };
}

/**
 * The folder of a new library: a text field with the folders of the server below it, one level at a time. Choosing one
 * fills the field and shows the ones inside it, to go further down; typing narrows the list down, and a "/" opens a
 * folder. The first level comes with the drawer, the others from GET /libraries/folders as they are needed, each once
 * while the form is there.
 *
 * A folder that contains a library cannot become one, but its other folders can: it is only a step on the way.
 *
 * As the control of a Form.Item it gets `id`, `value` and `onChange` from it.
 *
 * @param {string} [value]
 * @param {(value: string) => void} [onChange]
 * @param {string[]} roots the allowed folders
 * @param {{path: string, contains_library: boolean}[]} folders their first level
 */
export default function LibraryFolderInput({ value = '', onChange, roots, folders, ...props }) {
    const api = useBackendApi();
    const [open, setOpen] = React.useState(false);
    // The folders right inside each folder asked for, by its path; none for one the server refuses. A request that got
    // no answer (the network, a disk that wakes up) leaves nothing, and is sent again when the text changes or the
    // field is entered again
    const [levels, setLevels] = React.useState({});
    const requested = React.useRef(new Set());
    React.useEffect(() => {
        // The drawer was read again: a library was added or deleted, and what is known may no longer be offered
        setLevels({});
        requested.current = new Set();
    }, [folders]);

    const text = value ?? '';
    const { parent, name } = parse(text);
    const isRoot = roots.some(root => clean(root) === parent);
    const known = [...folders, ...Object.values(levels).flat()];
    // The text is a folder of the list: the ones inside it are the next step
    const chosen = name !== '' ? known.find(folder => folder.path === clean(text)) : undefined;

    // Below an allowed folder, as it is configured or by the real path the server gives
    const isBelowRoots = roots.some(root => parent.startsWith(`${clean(root)}/`))
        || known.some(folder => parent === folder.path || parent.startsWith(`${folder.path}/`));
    const ofRoot = isRoot ? folders.filter(folder => folder.path.slice(0, folder.path.lastIndexOf('/')) === parent) : [];
    // The levels the text needs: its own and the one below a chosen folder. The first level came with the drawer, but the
    // folders of a root that is a link have their real path, and cannot be told from the ones of another root
    const asksForParent = isBelowRoots || (isRoot && ofRoot.length === 0);
    const needed = [...(asksForParent ? [parent] : []), ...(chosen ? [chosen.path] : [])].filter(path => !levels[path]);
    const missing = open ? needed.join('\n') : '';
    // A chosen folder is a whole path, one being typed is not yet
    const delay = chosen ? 0 : TYPING_MS;
    React.useEffect(() => {
        if (missing === '') {
            return undefined;
        }
        const timer = setTimeout(() => {
            const asked = requested.current;
            missing.split('\n').filter(path => !asked.has(path)).forEach(path => {
                asked.add(path);
                api.libraries().folders(path)
                    .then(res => res.data.folders, err => {
                        const status = err.response?.status ?? 0;
                        if (status >= 400 && status < 500) {
                            return [];
                        }
                        asked.delete(path);
                        return null;
                    })
                    // Not after the drawer was read again
                    .then(found => found && asked === requested.current && setLevels(previous => ({ ...previous, [path]: found })));
            });
        }, delay);
        return () => clearTimeout(timer);
    }, [api, missing, delay, text]);

    const siblings = asksForParent ? (levels[parent] ?? []) : (isRoot ? ofRoot : folders);
    // Without a root before it, the text is looked for anywhere in the paths ("novel", "elements")
    const matches = siblings.filter(folder => folder !== chosen && folder.path !== chosen?.path
        && (isRoot || isBelowRoots ? nameOf(folder.path).toLowerCase().includes(name) : folder.path.toLowerCase().includes(text.trim().toLowerCase())));
    const shown = [...(chosen ? levels[chosen.path] ?? [] : []), ...matches];

    // Choosing closes the list: it opens again on the folders inside the chosen one
    const goesOn = React.useRef(false);

    return <AutoComplete
        {...props}
        value={text}
        // The text typed, or the value of the option chosen
        onChange={next => onChange?.(next?.startsWith(`${OPTION}/`) ? next.slice(OPTION.length) : next ?? '')}
        onSelect={() => {
            goesOn.current = true;
        }}
        open={open && shown.length > 0}
        onOpenChange={next => {
            setOpen(next || goesOn.current);
            goesOn.current = false;
        }}
        // The list says nothing when it was empty, thus closed already: coming back to the field asks again what failed
        onBlur={() => setOpen(false)}
        options={shown.map(folder => ({
            value: OPTION + folder.path,
            label: <Flex justify="space-between" gap="small">
                <Text ellipsis>{folder.path}</Text>
                {folder.contains_library && <Text type="secondary" style={{ flexShrink: 0 }}>contains a library</Text>}
            </Flex>,
        }))}
        // The list is already the one for the text
        showSearch={{ filterOption: false }}
        // Nor the first one whatever it is
        defaultActiveFirstOption={false}
        placeholder={`${roots[0]}/…`}
        maxLength={255}
    />;
}
