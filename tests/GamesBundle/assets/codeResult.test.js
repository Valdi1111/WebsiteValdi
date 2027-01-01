import assert from "node:assert/strict";
import { test } from "node:test";
import { codeResult } from "../../../src/GamesBundle/assets/components/codes/codeResult.js";

const result = (outcome, answerCode = null) => codeResult({ outcome, answer_code: answerCode });

test("every outcome of the API has a label", () => {
    const labels = ["redeemed", "confirmed", "already_used", "refused", "uncertain", "missed"].map((outcome) => result(outcome).label);
    assert.deepEqual(labels, ["Redeemed", "Marked by you", "Already used", "Refused", "Uncertain", "Not redeemed"]);
});

test("a refused code tells the answer of the publisher, when there is one", () => {
    assert.equal(result("refused", -2006).hint, "Answer code: -2006");
    assert.equal(result("refused").hint, undefined);
});

test("only a refused code tells the answer", () => {
    assert.equal(result("redeemed", 0).hint, undefined);
    assert.equal(result("already_used", -2017).hint, undefined);
    assert.equal(result("uncertain").hint, "Processed before the site kept the answer");
});
