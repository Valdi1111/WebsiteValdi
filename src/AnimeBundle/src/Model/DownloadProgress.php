<?php

namespace App\AnimeBundle\Model;

/**
 * One progress line of yt-dlp, as YtDlpProgressParser reads it. Sizes and speeds are kept as yt-dlp prints them
 * ("350.00MiB", "2.00MiB/s"): they are only shown.
 */
readonly class DownloadProgress
{
    public function __construct(
        /** 0–100, null when yt-dlp does not know (no size yet); from the fragments when it has only those */
        public ?float   $percent,
        /** The total size, null when unknown */
        public ?string  $total = null,
        /** The total is an estimate (fragmented downloads: "~ 350.00MiB") */
        public bool     $estimated = false,
        /** The size downloaded so far, when yt-dlp prints it instead of a percentage */
        public ?string  $downloaded = null,
        public ?string  $speed = null,
        /** Time left, "01:23" or "1:02:03" */
        public ?string  $eta = null,
        /** Fragment being downloaded and fragment count, for fragmented downloads */
        public ?int     $fragment = null,
        public ?int     $fragments = null,
        /** The final line ("100% of 350.00MiB in 00:04:15") */
        public bool     $finished = false,
        /** Elapsed time of the final line */
        public ?string  $elapsed = null,
    ) {
    }

    /**
     * @return array{percent: ?float, total: ?string, estimated: bool, downloaded: ?string, speed: ?string, eta: ?string, fragment: ?int, fragments: ?int, finished: bool}
     */
    public function toArray(): array
    {
        return [
            'percent' => $this->percent,
            'total' => $this->total,
            'estimated' => $this->estimated,
            'downloaded' => $this->downloaded,
            'speed' => $this->speed,
            'eta' => $this->eta,
            'fragment' => $this->fragment,
            'fragments' => $this->fragments,
            'finished' => $this->finished,
        ];
    }

    /**
     * A line for the log: "42.0% of ~350.00MiB at 2.00MiB/s, ETA 01:23 (frag 10/80)"
     */
    public function describe(): string
    {
        $text = $this->percent !== null ? sprintf('%.1f%%', $this->percent) : ($this->downloaded ?? '?');
        if ($this->total !== null) {
            $text .= ' of ' . ($this->estimated ? '~' : '') . $this->total;
        }
        if ($this->speed !== null) {
            $text .= ' at ' . $this->speed;
        }
        if ($this->eta !== null) {
            $text .= ', ETA ' . $this->eta;
        }
        if ($this->elapsed !== null) {
            $text .= ' in ' . $this->elapsed;
        }
        if ($this->fragment !== null) {
            $text .= sprintf(' (frag %d%s)', $this->fragment, $this->fragments !== null ? '/' . $this->fragments : '');
        }

        return $text;
    }
}
