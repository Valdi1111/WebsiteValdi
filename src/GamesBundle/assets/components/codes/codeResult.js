const RESULTS = {
    redeemed: { label: "Redeemed", color: "success" },
    confirmed: { label: "Marked by you", color: "blue" },
    already_used: { label: "Already used", color: "default" },
    refused: { label: "Refused", color: "error" },
    uncertain: { label: "Uncertain", color: "warning", hint: "Processed before the site kept the answer" },
    missed: { label: "Not redeemed", color: "default", hint: "It left the list of the active codes before you marked it" },
};

/**
 * The tag of a code of the history, with the text of its tooltip when there is more to say.
 *
 * @param {{ outcome: string, answer_code: number|null }} code
 * @returns {{ label: string, color: string, hint?: string }}
 */
export function codeResult({ outcome, answer_code: answerCode }) {
    return outcome === "refused" && answerCode !== null
        ? { ...RESULTS.refused, hint: `Answer code: ${answerCode}` }
        : RESULTS[outcome];
}
