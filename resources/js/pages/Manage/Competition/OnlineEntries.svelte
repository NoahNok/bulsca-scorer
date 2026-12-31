<!--
    A competition's Online entries (manage.competitions.online_entries), under Entries & Leagues in
    CompetitionLayout: what people have sent through the Entry form, those waiting for an Organiser first.
    Accept all takes every one with nothing to decide, and says why it left the rest.
-->
<script lang="ts">
    import { confirm } from "@/lib/confirm";
    import { plural } from "@/lib/plural";
    import Alert from "@/manage/components/Alert.svelte";
    import EmptyState from "@/manage/components/EmptyState.svelte";
    import PageHeading from "@/manage/components/PageHeading.svelte";
    import RowTable, { rowLink } from "@/manage/components/RowTable.svelte";
    import OnlineEntryBadge from "@/manage/entries/OnlineEntryBadge.svelte";
    import PaymentBadge from "@/manage/entries/PaymentBadge.svelte";
    import type { CompetitionHeader, OnlineEntryStatus, PaymentStatus } from "@/manage/types";
    import { entries as entriesPage } from "@/routes/manage/competitions";
    import { accept_all } from "@/routes/manage/competitions/online_entries";
    import { Link, router } from "@inertiajs/svelte";

    type Row = {
        id: string;
        title: string;
        /** Who sent it */
        from: string;
        sent: string | null;
        status: OnlineEntryStatus;
        needsReview: boolean;
        /** By whoever sent it, once the competition was over, so it can't be reviewed any more */
        namesRemoved: boolean;
        inCompetition: boolean;
        /** Accepted, and an Organiser let them change it after entries closed */
        changesAllowed: boolean;
        /** Why Accept all would leave it */
        reasons: string[];
        /** Null when they can't open Finance */
        payment: PaymentStatus | null;
        url: string;
    };

    let {
        competition,
        entries,
        drafts,
        acceptAll,
        result,
        heatsUrl,
        orderTotalsUrl,
    }: {
        competition: CompetitionHeader;
        entries: Row[];
        /** Started, but not sent */
        drafts: number;
        /** unpaid: of those ready, how many have something left to pay. 0 when they can't open Finance */
        acceptAll: { ready: number; unpaid: number; overLimits: string[]; affectsOrders: boolean };
        result: { accepted: string[]; skipped: { title: string; reasons: string[] }[]; affectsOrders: boolean } | null;
        heatsUrl: string | null;
        /** Null when there's no entry form */
        orderTotalsUrl: string | null;
    } = $props();

    const sections = $derived(
        [
            { title: "To review", rows: entries.filter((entry) => entry.needsReview) },
            { title: "Never reviewed", rows: entries.filter((entry) => entry.status === "sent" && !entry.needsReview) },
            { title: "Sent back", rows: entries.filter((entry) => entry.status === "sent_back") },
            { title: "Accepted", rows: entries.filter((entry) => entry.status === "accepted") },
            { title: "Declined", rows: entries.filter((entry) => entry.status === "declined") },
            { title: "Withdrawn", rows: entries.filter((entry) => entry.status === "withdrawn" && !entry.needsReview) },
        ].filter((section) => section.rows.length > 0),
    );

    let accepting = $state(false);

    async function acceptEvery() {
        const warnings = [
            acceptAll.unpaid > 0 ? `${plural(acceptAll.unpaid, "entry hasn't", "entries haven't")} been paid in full.` : "",
            ...acceptAll.overLimits.map((limit) => `You'll have ${limit}.`),
            acceptAll.affectsOrders ? "Your heats and SERC orders won't be updated for them." : "",
        ];
        const ok = await confirm({
            title: `Accept ${plural(acceptAll.ready, "entry", "entries")}?`,
            description: ["They join the competition, and everyone is emailed.", ...warnings].filter(Boolean).join(" "),
            confirmLabel: "Accept all",
        });
        if (ok) router.post(accept_all(competition.id), {}, { onStart: () => (accepting = true), onFinish: () => (accepting = false) });
    }
</script>

<svelte:head>
    <title>Online entries - {competition.name} - Scoring.Events</title>
</svelte:head>

<PageHeading
    back={{ href: entriesPage(competition.id).url, label: "Entries & Leagues" }}
    title="Online entries"
    lead={drafts > 0 ? `${plural(drafts, "more has", "more have")} been started but not sent.` : "What people have sent through your entry form."}
>
    {#snippet actions()}
        {#if orderTotalsUrl}<Link href={orderTotalsUrl} class="v2-btn">Order totals</Link>{/if}
        {#if acceptAll.ready > 0}
            <button type="button" class="v2-btn v2-btn-primary" disabled={accepting} onclick={acceptEvery}>Accept all</button>
        {/if}
    {/snippet}
</PageHeading>

{#if result}
    <div class="mb-8 flex flex-col gap-3">
        {#if result.accepted.length > 0}
            <Alert tone="success" title="Accepted {plural(result.accepted.length, 'entry', 'entries')}">
                {result.accepted.join(" · ")}
                {#if result.affectsOrders}
                    <br />Your heats and SERC orders don't include them yet.
                    {#if heatsUrl}<a href={heatsUrl} class="v2-link-inline">Go to Heats & Draws</a>{/if}
                {/if}
            </Alert>
        {/if}
        {#if result.skipped.length > 0}
            <Alert tone="warning" title="Left {plural(result.skipped.length, 'entry', 'entries')} for you to check">
                <ul>
                    {#each result.skipped as skipped, i (i)}<li>{skipped.title}: {skipped.reasons.join(", ")}</li>{/each}
                </ul>
            </Alert>
        {/if}
    </div>
{/if}

{#each sections as section (section.title)}
    <section class="mt-8 first-of-type:mt-0" aria-label={section.title}>
        <h3 class="mb-2 text-lg font-extrabold uppercase">{section.title} <span class="text-v2-muted">{section.rows.length}</span></h3>
        <RowTable rows={section.rows} columns={["Entry", "Sent", "Status"]}>
            {#snippet row(entry)}
                <td>
                    <Link href={entry.url} class={rowLink}>{entry.title}</Link>
                    <span class="block text-sm text-v2-muted">
                        {entry.from}<span class="sm:hidden">{entry.sent ? ` · ${entry.sent}` : ""}</span>
                    </span>
                    {#if entry.reasons.length > 0}<span class="block text-sm text-v2-warning-text">Check: {entry.reasons.join(", ")}</span>{/if}
                </td>
                <td class="text-sm whitespace-nowrap text-v2-muted max-sm:hidden">{entry.sent}</td>
                <td>
                    <span class="flex flex-wrap items-center justify-end gap-2">
                        {#if entry.inCompetition && entry.status === "sent"}<span class="v2-badge is-provisional">Changes</span>{/if}
                        {#if entry.changesAllowed}<span class="v2-badge">Changes allowed</span>{/if}
                        {#if entry.namesRemoved}<span class="v2-badge">Names removed</span>{/if}
                        {#if entry.payment && entry.payment !== "nothing"}<PaymentBadge status={entry.payment} />{/if}
                        <OnlineEntryBadge status={entry.status} />
                    </span>
                </td>
            {/snippet}
        </RowTable>
    </section>
{:else}
    <EmptyState>Nobody has sent an entry yet.</EmptyState>
{/each}
