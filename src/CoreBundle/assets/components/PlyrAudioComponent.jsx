import useResume from "@CoreBundle/components/playback/useResume";
import React from "react";
import "plyr/dist/plyr.css";
import Plyr from "plyr";

/**
 * Plyr wrapper for audio
 * @param {string} src base api url
 * @param {string} type file type
 * @param {?import("@CoreBundle/components/playback/playback").Playback} [playback] see PlyrVideoComponent
 * @returns {JSX.Element}
 * @constructor
 */
export default function PlyrAudioComponent({ src, type = "audio/mp3", playback = null }) {
    /**
     * Reference to div container
     * @type {React.MutableRefObject<HTMLDivElement>}
     */
    const containerRef = React.useRef(null);
    /**
     * Reference to Plyr instance
     * @type {React.MutableRefObject<Plyr>}
     */
    const plyrInstance = React.useRef();
    const { attach, resumeButton } = useResume(playback);

    React.useEffect(() => {
        if (!containerRef.current) {
            return;
        }

        // Create audio element handled by Plyr (not by React)
        const audio = document.createElement("audio");
        audio.src = src;
        audio.setAttribute("controls", "");
        containerRef.current.appendChild(audio);

        // Observer listening to container size. It can still be called when the container is gone, before the cleanup
        const resizeObserver = new ResizeObserver(entries => {
            for (let entry of entries) {
                const volumeControl = containerRef.current?.querySelector(".plyr__controls__item.plyr__volume");
                if (volumeControl) {
                    volumeControl.style.display = entry.contentRect.width > 768 ? "flex" : "none";
                }
            }
        });
        resizeObserver.observe(audio);

        // Initialize Plyr
        plyrInstance.current = new Plyr(audio, {
            keyboard: {
                focus: true,
                global: true,
            },
            tooltips: {
                controls: true,
                seek: true
            },
            controls: [
                'play-large', // The large play button in the center
                //'restart', // Restart playback
                'rewind', // Rewind by the seek time (default 10 seconds)
                'play', // Play/pause playback
                'fast-forward', // Fast forward by the seek time (default 10 seconds)
                'progress', // The progress bar and scrubber for playback and buffering
                'current-time', // The current time of playback
                //'duration', // The full duration of the media
                'mute', // Toggle mute
                'volume', // Volume control
                'captions', // Toggle captions
                'settings', // Settings menu
                //'pip', // Picture-in-picture (currently Safari only)
                'airplay', // Airplay (currently Safari only)
                //'download', // Show a download button with a link to either the current source or a custom URL you specify in your options
                //'fullscreen', // Toggle fullscreen
            ]
        });
        const detach = attach(audio);
        // Cleanup
        return () => {
            detach();
            resizeObserver.disconnect();
            try {
                plyrInstance.current?.destroy();
                plyrInstance.current = null;
            } catch (e) {
                console.warn("Error on Plyr cleanup:", e);
            }

            // Remove any additional nodes
            if (containerRef.current) {
                containerRef.current.innerHTML = "";
            }
        };
    }, [src, attach]);

    return <div>
        <div ref={containerRef}/>
        {resumeButton && <div style={{ textAlign: "center", marginTop: 8 }}>{resumeButton}</div>}
    </div>;

}