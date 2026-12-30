<!--
    What everyone accepted has asked for (manage.competitions.online_entries.order_totals), under Online entries
    in CompetitionLayout: a count for each answer, or the answers themselves when they're written, to place
    orders from. Also a CSV.
-->
<script lang="ts">
    import { plural } from "@/lib/plural";
    import Alert from "@/manage/components/Alert.svelte";
    import EmptyState from "@/manage/components/EmptyState.svelte";
    import PageHeading from "@/manage/components/PageHeading.svelte";
    import type { CompetitionHeader } from "@/manage/types";
    import { online_entries } from "@/routes/manage/competitions";

    let {
        competition,
        entered,
        questions,
        waiting,
        answersDeleted,
        csvUrl,
    }: {
        competition: CompetitionHeader;
        /** Clubs, teams and competitors in the competition from accepted entries */
        entered: { label: string; count: number }[];
        /** A row is a count, or one written answer and who gave it */
        questions: { id: number; label: string; scope: string; rows: { answer: string; count: number | null; who: string | null }[] }[];
        /** Entries to review, which aren't counted */
        waiting: number;
        answersDeleted: boolean;
        csvUrl: string;
    } = $props();
    const anyEntered = $derived(entered.some((kind) => kind.count > 0));
</script>

<svelte:head>
    <title>Order totals - {competition.name} - Scoring.Events</title>
</svelte:head>

<PageHeading back={{ href: online_entries(competition.id).url, label: "Online entries" }} title="Order totals" lead="What's in the online entries you've accepted. Anything you added by hand isn't counted.">
    {#snippet actions()}
        {#if anyEntered || questions.length > 0}<a href={csvUrl} class="v2-btn" download>Download CSV</a>{/if}
    {/snippet}
</PageHeading>

<div class="max-w-2xl">
    {#if waiting > 0}
        <Alert tone="info" title="{plural(waiting, 'entry', 'entries')} to review">These totals don't include anything you haven't accepted.</Alert>
    {/if}

    {#if anyEntered}
        <section class="mt-8" aria-labelledby="ot-entered">
            <h3 id="ot-entered" class="mb-2 text-lg font-extrabold">Entered</h3>
            <table class="w-full border-b border-v2-border text-left text-[0.9375rem]">
                <thead class="sr-only"><tr><th scope="col">Kind</th><th scope="col">How many</th></tr></thead>
                <tbody>
                    {#each entered as kind (kind.label)}
                        <tr class="*:border-t *:border-v2-border *:py-2">
                            <td class="pr-4">{kind.label}</td>
                            <td class="w-px whitespace-nowrap text-right font-bold tabular-nums">{kind.count}</td>
                        </tr>
                    {/each}
                </tbody>
            </table>
        </section>
    {/if}

    {#each questions as question (question.id)}
        <section class="mt-8" aria-labelledby="ot-{question.id}">
            <h3 id="ot-{question.id}" class="mb-2 text-lg font-extrabold wrap-anywhere">{question.label}</h3>
            <table class="w-full border-b border-v2-border text-left text-[0.9375rem]">
                <thead class="sr-only"><tr><th scope="col">Answer</th><th scope="col">How many, or who</th></tr></thead>
                <tbody>
                    {#each question.rows as row, i (i)}
                        <tr class="*:border-t *:border-v2-border *:py-2 *:align-top">
                            <td class="pr-4 wrap-anywhere">{row.answer}</td>
                            {#if row.count !== null}
                                <td class="w-px whitespace-nowrap text-right font-bold tabular-nums">{row.count}</td>
                            {:else}
                                <td class="w-2/5 text-right text-sm wrap-anywhere text-v2-muted">{row.who}</td>
                            {/if}
                        </tr>
                    {/each}
                </tbody>
            </table>
        </section>
    {/each}

    {#if answersDeleted}
        <p class="mt-8 text-sm text-v2-muted">Answers to your questions have been deleted, as they're only kept for a while after the competition.</p>
    {:else if !anyEntered && questions.length === 0}
        <EmptyState class="mt-5">Nothing yet. Accept an online entry to see totals here.</EmptyState>
    {/if}
</div>
