<!--
    A competition's Finance tab (manage.competitions.finance), on its own access so a treasurer can have only
    this: what's owed, paid, outstanding and expected from Online entries, what it's for, and each entry's
    balance, with Mark as paid. Any other Payment is recorded on the entry's own page.
-->
<script lang="ts">
    import { confirm } from "@/lib/confirm";
    import { shortDate } from "@/lib/dates";
    import { money } from "@/lib/money";
    import { plural } from "@/lib/plural";
    import { toastError } from "@/lib/toast.svelte";
    import ChipGroup from "@/manage/components/ChipGroup.svelte";
    import EmptyState from "@/manage/components/EmptyState.svelte";
    import RowTable, { rowLink } from "@/manage/components/RowTable.svelte";
    import OnlineEntryBadge from "@/manage/entries/OnlineEntryBadge.svelte";
    import PaymentBadge, { PAYMENT_LABELS } from "@/manage/entries/PaymentBadge.svelte";
    import type { CompetitionHeader, EntryBalance, OnlineEntryStatus, PaymentStatus } from "@/manage/types";
    import { remind_all } from "@/routes/manage/competitions/finance";
    import { store } from "@/routes/manage/competitions/finance/payments";
    import { Link, router } from "@inertiajs/svelte";

    let {
        competition,
        overview,
        items,
        entries,
        remind,
        payBy,
        entryFormUrl,
        csvUrl,
    }: {
        competition: CompetitionHeader;
        /** In pence. paidEarly is for entries that aren't accepted, and is in paid too */
        overview: { owed: number; paid: number; outstanding: number; expected: number; paidEarly: number; overpaid: number };
        /** quantity is null when it's several things in one */
        items: { key: string; label: string; quantity: number | null; owed: number; expected: number }[];
        entries: {
            id: string;
            title: string;
            /** What they put on a payment */
            reference: string;
            from: string;
            entryStatus: OnlineEntryStatus;
            accepted: boolean;
            payment: EntryBalance;
            url: string;
        }[];
        /** people would be emailed now, of the entries owing. `now` is false at night */
        remind: { people: number; owing: number; now: boolean };
        payBy: string | null;
        /** Null when they can't open it */
        entryFormUrl: string | null;
        csvUrl: string;
    } = $props();

    const figures = $derived([
        { label: "Owed", amount: overview.owed, hint: "For entries you've accepted" },
        {
            label: "Paid",
            amount: overview.paid,
            hint: [
                overview.paidEarly > 0 ? `${money(overview.paidEarly)} for entries not accepted` : "",
                overview.overpaid > 0 ? `${money(overview.overpaid)} overpaid` : "",
            ]
                .filter(Boolean)
                .join(", "),
        },
        { label: "Outstanding", amount: overview.outstanding, hint: "Left to pay of what's owed" },
        { label: "Expected", amount: overview.expected, hint: "What accepting the rest would add" },
    ]);

    let picked = $state<PaymentStatus | null>(null);
    const filters = $derived(
        (Object.keys(PAYMENT_LABELS) as PaymentStatus[])
            .map((id) => ({ id, count: entries.filter((entry) => entry.payment.status === id).length }))
            .filter(({ id, count }) => count > 0 || id === picked)
            .map(({ id, count }) => ({ id, name: `${PAYMENT_LABELS[id]} ${count}` })),
    );
    const shown = $derived(picked ? entries.filter((entry) => entry.payment.status === picked) : entries);

    let sending = $state(false);

    async function remindEveryone() {
        const ok = await confirm({
            title: `Email ${plural(remind.people, "person", "people")} about payment?`,
            description: "Everyone with something left to pay, whether or not you've accepted their entry. Anyone reminded in the last 3 days, or who has turned reminders off, is left out.",
            confirmLabel: "Send reminders",
        });
        if (!ok) return;
        router.post(
            remind_all(competition.id),
            {},
            {
                preserveScroll: true,
                onStart: () => (sending = true),
                onFinish: () => (sending = false),
                onError: (errors) => toastError("Not sent", errors.remind),
            },
        );
    }

    let paying = $state(false);

    async function markPaid({ id, title, payment }: (typeof entries)[number]) {
        const ok = await confirm({
            title: `Mark ${money(payment.balance)} as paid?`,
            description: `Records it as received today for ${title}. To record part of it or another date, open the entry.`,
            confirmLabel: "Mark as paid",
        });
        if (!ok) return;
        router.post(
            store({ comp: competition.id, entry: id }),
            { balance: payment.balance },
            {
                preserveScroll: true,
                preserveState: true,
                onStart: () => (paying = true),
                onFinish: () => (paying = false),
                onError: (errors) => toastError("Not recorded", errors.balance),
            },
        );
    }

    const heading = "mb-2 text-lg font-extrabold uppercase";
    const number = "w-px pl-4 whitespace-nowrap text-right tabular-nums";
</script>

<svelte:head>
    <title>Finance - {competition.name} - Scoring.Events</title>
</svelte:head>

<div class="mb-6 flex flex-wrap items-start justify-between gap-4">
    <div class="min-w-0">
        <h2 class="text-2xl font-extrabold uppercase">Finance</h2>
        <p class="mt-[0.35rem] text-[0.9375rem]/[1.6] text-v2-muted">
            What online entries come to, and what you've recorded as paid, less refunds. Anything you added by hand isn't counted.
            {#if payBy}Payment is due by {shortDate(payBy)}.{/if}
        </p>
    </div>
    <div class="flex flex-wrap gap-2">
        {#if entries.length > 0}<a href={csvUrl} class="v2-btn" download>Download CSV</a>{/if}
        {#if remind.owing > 0}
            <button type="button" class="v2-btn v2-btn-primary" disabled={sending || !remind.now || remind.people === 0} onclick={remindEveryone}>Remind about payment</button>
        {/if}
    </div>
</div>

{#if entries.length === 0}
    <EmptyState>
        Nothing yet. What people owe shows here once they send online entries.
        {#if entryFormUrl}<Link href={entryFormUrl} class="v2-link-inline">Set up your entry form and prices</Link>{/if}
    </EmptyState>
{:else}
    {#if remind.owing > 0 && (!remind.now || remind.people === 0)}
        <p class="mb-6 text-sm text-v2-muted">
            {remind.now
                ? "There's nobody to remind now: everyone who owes was reminded in the last 3 days, or has turned reminders off."
                : "Reminders can be sent from 09:00 to 20:00, UK time."}
        </p>
    {/if}

    <dl class="grid grid-cols-2 gap-3 lg:grid-cols-4">
        {#each figures as figure (figure.label)}
            <div class="rounded-xl border border-v2-border bg-v2-card p-4">
                <dt class="text-sm font-semibold text-v2-muted">{figure.label}</dt>
                <dd class="mt-1 text-2xl font-extrabold wrap-anywhere tabular-nums">{money(figure.amount)}</dd>
                {#if figure.hint}<dd class="mt-1 text-sm text-v2-muted">{figure.hint}</dd>{/if}
            </div>
        {/each}
    </dl>

    <section class="mt-10" aria-labelledby="fi-entries">
        <h3 id="fi-entries" class={heading}>Entries</h3>
        <ChipGroup label="Payment" options={filters} value={picked} onpick={(id) => (picked = id)} all="All {entries.length}" class="mb-3" />
        <RowTable rows={shown} columns={["Entry", "Paid", "Total", "Status"]}>
            {#snippet row(entry)}
                <td>
                    <Link href={entry.url} class={rowLink}>{entry.title}</Link>
                    <span class="block text-sm text-v2-muted">{entry.from} · <span class="tabular-nums">{entry.reference}</span></span>
                    <span class="block text-sm text-v2-muted tabular-nums sm:hidden">{money(entry.payment.paid)} of {money(entry.payment.total)}</span>
                </td>
                <td class="text-right text-sm whitespace-nowrap text-v2-muted tabular-nums max-sm:hidden">{money(entry.payment.paid)} of</td>
                <td class="w-px text-right font-bold whitespace-nowrap tabular-nums max-sm:hidden">{money(entry.payment.total)}</td>
                <td>
                    <span class="flex flex-wrap items-center justify-end gap-2">
                        {#if entry.entryStatus !== "accepted"}
                            {#if entry.accepted && entry.entryStatus === "sent"}<span class="v2-badge">Changes sent</span>{:else}<OnlineEntryBadge status={entry.entryStatus} />{/if}
                        {/if}
                        <PaymentBadge status={entry.payment.status} />
                        {#if entry.payment.balance > 0}
                            <button type="button" class="v2-btn v2-btn-sm v2-over-row" disabled={paying} aria-label="Mark {entry.title} as paid" onclick={() => markPaid(entry)}>Mark as paid</button>
                        {/if}
                    </span>
                </td>
            {/snippet}
        </RowTable>
    </section>

    {#if items.length > 0}
        <section class="mt-10 max-w-2xl" aria-labelledby="fi-items">
            <h3 id="fi-items" class={heading}>What it's for</h3>
            <table class="w-full border-b border-v2-border text-left text-[0.9375rem]">
                <thead>
                    <tr class="text-[0.8125rem] text-v2-muted *:py-2 *:font-semibold">
                        <th scope="col"><span class="sr-only">Item</span></th>
                        <th scope="col" class={number}>Accepted</th>
                        <th scope="col" class={number}>Owed</th>
                        <th scope="col" class={number}>Expected</th>
                    </tr>
                </thead>
                <tbody>
                    {#each items as item (item.key)}
                        <tr class="*:border-t *:border-v2-border *:py-2 *:align-top">
                            <td class="wrap-anywhere">{item.label}</td>
                            <td class="{number} text-v2-muted">{item.quantity ?? ""}</td>
                            <td class="{number} font-bold">{money(item.owed)}</td>
                            <td class="{number} text-v2-muted">{item.expected ? money(item.expected) : "–"}</td>
                        </tr>
                    {/each}
                </tbody>
            </table>
        </section>
    {/if}
{/if}
