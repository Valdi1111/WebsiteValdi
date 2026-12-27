import { formatPosition, isWatched, trackPlayback } from "@CoreBundle/components/playback/playback";
import { HistoryOutlined } from "@ant-design/icons";
import { Button } from "antd";
import React from "react";

// Seconds of playback without taking the offer, before the place where the file was left is given up
const KEEP_FOR = 60;

/**
 * Resumes a player from where the user left its file.
 *
 * A file that was left halfway offers "Resume from 12:34", next to the play button of the player, which starts from the
 * beginning. As long as it is offered that place stays saved: the offer ends when the user takes it, plays past it, or
 * plays for a minute without it.
 *
 * @param {?import("@CoreBundle/components/playback/playback").Playback} playback null: nothing is saved or offered
 * @returns {{attach: (media: HTMLMediaElement) => (() => void), resumeButton: ?React.ReactNode}} `attach`: to call with the
 *          element the player plays; it returns what to call before the player goes. It changes with `playback`
 */
export default function useResume(playback) {
    const [offer, setOffer] = React.useState(null);

    const attach = React.useCallback(media => {
        setOffer(null);
        if (!playback) {
            return () => {};
        }
        // Where the file was left, while the user may still go back there: no save replaces it. Any place until the server
        // answers, null once it is given up
        let kept = Infinity;
        const giveUp = () => {
            kept = null;
            setOffer(null);
        };
        const resume = position => {
            const seek = () => {
                media.currentTime = position;
            };
            if (media.readyState > 0) {
                seek();
            } else {
                media.addEventListener("loadedmetadata", seek, { once: true });
            }
            media.play().catch(() => {});
            giveUp();
        };
        playback.load().catch(() => null).then(saved => {
            if (kept === null) {
                return;
            }
            if (saved?.position > 0 && !isWatched(saved)) {
                kept = saved.position;
                setOffer({ position: saved.position, resume: () => resume(saved.position) });
            } else {
                kept = null;
            }
        });
        const stop = trackPlayback(media, (position, duration, played) => {
            if (kept !== null && position <= kept && played < KEEP_FOR) {
                return;
            }
            giveUp();
            playback.save(position, duration);
        });
        return () => {
            stop();
            kept = null;
        };
    }, [playback]);

    return {
        attach,
        resumeButton: offer && (
            <Button type="primary" icon={<HistoryOutlined/>} onClick={offer.resume}>
                Resume from {formatPosition(offer.position)}
            </Button>
        ),
    };
}
