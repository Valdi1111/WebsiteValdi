import React from "react";

/**
 * A choice of the reader kept in this browser (localStorage).
 *
 * @template T
 * @param {string} key
 * @param {T} fallback the value without a choice, or with one that is not valid any more
 * @param {(stored: string) => ?T} parse null when it is not valid
 * @returns {[T, (value: ?T) => void]} null takes the choice away
 */
export default function usePreference(key, fallback, parse) {
    const read = () => {
        const stored = localStorage.getItem(key);
        return stored === null ? null : parse(stored);
    };
    const [choice, setChoice] = React.useState(() => ({ key, value: read() }));
    // Another key (another series) has its own choice
    const { value } = choice.key === key ? choice : { value: read() };

    return [value ?? fallback, next => {
        if (next === null) {
            localStorage.removeItem(key);
        } else {
            localStorage.setItem(key, String(next));
        }
        setChoice({ key, value: next });
    }];
}
