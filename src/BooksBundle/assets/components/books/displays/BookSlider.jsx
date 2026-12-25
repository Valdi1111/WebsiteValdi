import { useBook } from "@BooksBundle/components/books/BookContext";
import { Slider } from "antd";
import React from "react";

/** Steps of the slider over the whole book */
const STEPS = 1000;

/**
 * The slider that scrolls through the book. It follows the page turns; dragging it only moves the handle (its tooltip
 * shows the percentage), and the book jumps when it is released.
 *
 * - The fraction foliate reports is where the page shown ends, so going "to" it would turn the page: nothing happens
 *   unless the value was changed by the user.
 * - No keyboard: the arrow keys turn the pages, also with the focus on the handle.
 * - In a right-to-left book it goes from right to left.
 */
export default function BookSlider() {
    const { location, ready, rtl, seekToFraction, setSliding } = useBook();
    const reached = Math.round((location.fraction ?? 0) * STEPS);
    // The value under the finger, kept until the book has jumped there
    const [dragged, setDragged] = React.useState(null);
    const draggedRef = React.useRef(null);

    const drag = value => {
        draggedRef.current = value;
        setDragged(value);
    };

    const release = value => {
        const changed = draggedRef.current !== null && value !== reached;
        draggedRef.current = null;
        if (!changed) {
            setDragged(null);
            return;
        }
        seekToFraction(value / STEPS).finally(() => {
            // Unless another drag has started meanwhile
            if (draggedRef.current === null) {
                setDragged(null);
            }
        });
    };

    const startSliding = () => {
        setSliding(true);
        const stop = () => {
            setSliding(false);
            window.removeEventListener('pointerup', stop);
            window.removeEventListener('pointercancel', stop);
        };
        window.addEventListener('pointerup', stop);
        window.addEventListener('pointercancel', stop);
    };

    const percentage = value => Math.round((dragged === null ? location.fraction ?? 0 : value / STEPS) * 100);

    return <div id="book-slider" onPointerDown={ready ? startSliding : undefined}>
        <Slider
            min={0}
            max={STEPS}
            value={dragged ?? reached}
            onChange={drag}
            onChangeComplete={release}
            disabled={!ready}
            keyboard={false}
            reverse={rtl}
            // Only while dragging: by itself antd ignores the touches, and keeps it open while the handle has the focus
            tooltip={{ open: dragged !== null, formatter: value => `${percentage(value)}%` }}
            ariaLabelForHandle="Position in the book"
            ariaValueTextFormatterForHandle={value => `${percentage(value)}%`}
        />
    </div>;
}
