<!--
    What online entries have asked for (manage.competitions.online_entries.order_totals), under Online entries in
    CompetitionLayout: a count for each answer, or the answers themselves when they're written, to place orders
    from. While entries are waiting for review, what they'd add is beside what's accepted. Also as a CSV, and another
    with a row for each person.
-->
<script lang="ts">
    import { plural } from "@/lib/plural";
    import Alert from "@/manage/components/Alert.svelte";
    import EmptyState from "@/manage/components/EmptyState.svelte";
    import PageHeading from "@/manage/components/PageHeading.svelte";
    import type { CompetitionHeader } from "@/manage/types";
    import { online_entries } from "@/routes/manage/competitions";

    /** `pending` is what accepting everything waiting would add, or take away. `who` is only for a written answer */
    type Row = { answer: string; accepted: number; pending: number; who: string | null };

    let {
        competition,
        entered,
        questions,
        waiting,
        answersDeleted,
        csvUrl,
        peopleCsvUrl,
    }: {
        competition: CompetitionHeader;
        /** Clubs, teams and competitors */
        entered: { label: string; accepted: number; pending: number }[];
        questions: { id: number; label: string; scope: string; rows: Row[] }[];
        /** Entries to review */
        waiting: number;
        answersDeleted: boolean;
        csvUrl: string;
        peopleCsvUrl: string;
    } = $props();

    const anyEntered = $derived(entered.some((kind) => kind.accepted || kind.pending));

    const signed = (count: number) => (count > 0 ? `+${count}` : count < 0 ? `−${-count}` : "–");
    const number = "w-20 whitespace-nowrap text-right tabular-nums";
</script>

<svelte:head>
    <title>Order totals - {competition.name} - Scoring.Events</title>
</svelte:head>

{#snippet counts(id: string, title: string, rows: Omit<Row, "who">[])}
    <section class="mt-8" aria-labelledby={id}>
        <h3 {id} class="mb-2 text-lg font-extrabold wrap-anywhere">{title}</h3>
        <table class="w-full border-b border-v2-border text-left text-[0.9375rem]">
            <thead>
                <tr class="text-[0.8125rem] text-v2-muted *:py-2 *:font-semibold">
                    <th scope="col"><span class="sr-only">Answer</span></th>
                    <th scope="col" class={number}>Accepted</th>
                    {#if waiting > 0}
                        <th scope="col" class={number}>Pending</th>
                        <th scope="col" class={number}>Total</th>
                    {/if}
                </tr>
            </thead>
            <tbody>
                {#each rows as row, i (i)}
                    <tr class="*:border-t *:border-v2-border *:py-2 *:align-top">
                        <td class="pr-4 wrap-anywhere">{row.answer}</td>
                        <td class="{number} font-bold">{row.accepted}</td>
                        {#if waiting > 0}
                            <td class="{number} text-v2-muted">{signed(row.pending)}</td>
                            <td class="{number} font-bold">{row.accepted + row.pending}</td>
                        {/if}
                    </tr>
                {/each}
            </tbody>
        </table>
    </section>
{/snippet}

<PageHeading
    back={{ href: online_entries(competition.id).url, label: "Online entries" }}
    title="Order totals"
    lead="What people have asked for in online entries. Anything you added by hand isn't counted."
>
    {#snippet actions()}
        {#if anyEntered || questions.length > 0}
            <a href={peopleCsvUrl} class="v2-btn" download>Who asked for what (CSV)</a>
            <a href={csvUrl} class="v2-btn" download>Totals (CSV)</a>
        {/if}
    {/snippet}
</PageHeading>

<div class="max-w-2xl">
    {#if waiting > 0}
        <Alert tone="info" title="{plural(waiting, 'entry', 'entries')} to review">
            Pending is what accepting {waiting === 1 ? "it" : "them all"} would add or take away. Drafts and entries you've sent back aren't included.
        </Alert>
    {/if}

    {#if anyEntered}
        {@render counts("ot-entered", "Entered", entered.map(({ label, ...kind }) => ({ answer: label, ...kind })))}
    {/if}

    {#each questions as question (question.id)}
        {#if question.rows.some((row) => row.who !== null)}
            <section class="mt-8" aria-labelledby="ot-{question.id}">
                <h3 id="ot-{question.id}" class="mb-2 text-lg font-extrabold wrap-anywhere">{question.label}</h3>
                <table class="w-full border-b border-v2-border text-left text-[0.9375rem]">
                    <thead class="sr-only"><tr><th scope="col">Answer</th><th scope="col">Who</th></tr></thead>
                    <tbody>
                        {#each question.rows as row, i (i)}
                            <tr class="*:border-t *:border-v2-border *:py-2 *:align-top">
                                <td class="pr-4 wrap-anywhere">
                                    {row.answer}
                                    {#if row.pending}<span class="v2-badge is-provisional ml-1">Pending</span>{/if}
                                </td>
                                <td class="w-2/5 text-right text-sm wrap-anywhere text-v2-muted">{row.who}</td>
                            </tr>
                        {/each}
                    </tbody>
                </table>
            </section>
        {:else}
            {@render counts(`ot-${question.id}`, question.label, question.rows)}
        {/if}
    {/each}

    {#if answersDeleted}
        <p class="mt-8 text-sm text-v2-muted">Answers to your questions have been deleted, as they're only kept for a while after the competition.</p>
    {:else if !anyEntered && questions.length === 0}
        <EmptyState class="mt-5">Nothing yet. Totals show here once people send their entries.</EmptyState>
    {/if}
</div>
