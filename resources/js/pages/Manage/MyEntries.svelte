<!--
    My entries: the Online entries of whoever's signed in, latest competition first, and a Basic account's
    home, so it also points Officials to the Digital Judge.
-->
<script lang="ts">
    import { shortDate } from "@/lib/dates";
    import { money } from "@/lib/money";
    import EmptyState from "@/manage/components/EmptyState.svelte";
    import RowTable, { rowLink } from "@/manage/components/RowTable.svelte";
    import OnlineEntryBadge from "@/manage/entries/OnlineEntryBadge.svelte";
    import type { OnlineEntryStatus } from "@/manage/types";
    import { Link } from "@inertiajs/svelte";

    let {
        entries,
        judgeUrl,
    }: {
        entries: { id: string; competition: string; when: string; status: OnlineEntryStatus; unsentChanges: boolean; toPay: number; /** Whose it is, when they're helping */ helping: string | null; url: string }[];
        judgeUrl: string;
    } = $props();
</script>

<svelte:head>
    <title>My entries - Scoring.Events</title>
</svelte:head>

<h1 class="mb-6 text-[1.75rem] font-extrabold uppercase">My entries</h1>

{#if entries.length > 0}
    <RowTable rows={entries} columns={["Date", "Competition", "Status"]}>
        {#snippet row(entry)}
            <td class="w-28 text-sm font-semibold whitespace-nowrap text-v2-muted max-sm:w-22">{shortDate(entry.when)}</td>
            <td>
                <Link href={entry.url} class={rowLink}>{entry.competition}</Link>
                {#if entry.helping}<span class="block text-sm wrap-anywhere text-v2-muted">Helping {entry.helping}</span>{/if}
            </td>
            <td>
                <span class="flex flex-wrap items-center justify-end gap-2">
                    {#if entry.unsentChanges && entry.status !== "withdrawn"}<span class="v2-badge is-provisional">Unsent changes</span>{/if}
                    {#if entry.toPay > 0}<span class="v2-badge is-provisional">{money(entry.toPay)} to pay</span>{/if}
                    <OnlineEntryBadge status={entry.status} />
                </span>
            </td>
        {/snippet}
    </RowTable>
{:else}
    <EmptyState>You haven't entered a competition yet. To enter one, open the link its Organiser gave you.</EmptyState>
{/if}

<p class="mt-6 text-sm text-v2-muted">
    Officiating? <a href={judgeUrl} class="v2-link">Go to Digital Judge</a>
</p>
