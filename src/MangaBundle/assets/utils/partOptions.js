import { isReadable } from "./parts.js";

/**
 * The parts that can be read, as the options of a selector. Several parts can have the same label: the folder tells
 * them apart, or the name of the file when they are in the same folder.
 *
 * @param {Object[]} parts Part
 * @returns {{value: number, label: string}[]}
 */
export default function partOptions(parts) {
    const readable = parts.filter(isReadable);
    const byLabel = Map.groupBy(readable, part => part.label);

    return readable.map(({ id, label, folder, name }) => {
        const same = byLabel.get(label);
        const inFolder = same.filter(part => part.folder === folder).length;
        const hint = [same.length > inFolder && folder, inFolder > 1 && name].filter(Boolean).join('/');
        return { value: id, label: hint ? `${label} (${hint})` : label };
    });
}
