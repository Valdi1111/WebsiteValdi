import MissingEpisodesCard from "@AnimeBundle/components/dashboard/MissingEpisodesCard";
import SequelsCard from "@AnimeBundle/components/dashboard/SequelsCard";
import { PendingOperationBanner, usePendingOperation } from "@AnimeBundle/components/season-folders/pendingOperation";
import PageBody from "@CoreBundle/components/layout/PageBody";
import usePageGap from "@CoreBundle/components/layout/usePageGap";
import React from "react";

// One column on a phone, and the whole width for the cards that there are
const COLUMNS = "repeat(auto-fit, minmax(min(100%, 520px), 1fr))";

/**
 * The first page of the anime site, for the admins: what there is to do, one card for each kind. Every card is about the
 * main tracker of the settings, which the server chooses, and loads with a request of its own: a slow disk does not hold
 * the others.
 */
export default function DashboardPage() {
    const gap = usePageGap(16);
    const pendingOperation = usePendingOperation();

    return (
        <PageBody>
            <PendingOperationBanner pendingOperation={pendingOperation} />
            <div style={{ display: "grid", gridTemplateColumns: COLUMNS, gap, alignItems: "start" }}>
                <MissingEpisodesCard operationPending={pendingOperation.pending !== null} />
                <SequelsCard />
            </div>
        </PageBody>
    );
}
