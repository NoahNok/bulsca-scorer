<!--
    One Online entry's money (manage.competitions.finance.show), under Finance in CompetitionLayout: what it
    comes to, the Payments recorded for it, and beside them recording one, or a refund (a Payment below
    nothing), and reminding whoever sent it. Payments can be recorded before it's accepted. They're never
    edited, only reversed.
-->
<script lang="ts">
    import { confirm } from "@/lib/confirm";
    import { shortDate } from "@/lib/dates";
    import { money } from "@/lib/money";
    import { toastError } from "@/lib/toast.svelte";
    import Alert from "@/manage/components/Alert.svelte";
    import Field from "@/manage/components/Field.svelte";
    import PageHeading from "@/manage/components/PageHeading.svelte";
    import SidebarPage from "@/manage/components/SidebarPage.svelte";
    import PaymentBadge from "@/manage/entries/PaymentBadge.svelte";
    import PriceLines from "@/manage/entries/PriceLines.svelte";
    import type { CompetitionHeader, EntryBalance, OnlineEntryStatus, PriceLine } from "@/manage/types";
    import { closeOnBackdrop } from "@/manage/ui";
    import { finance } from "@/routes/manage/competitions";
    import { remind as remindRoute } from "@/routes/manage/competitions/finance";
    import { reverse, store } from "@/routes/manage/competitions/finance/payments";
    import { store as storeRefund } from "@/routes/manage/competitions/finance/refunds";
    import { Form, Link, router } from "@inertiajs/svelte";

    let {
        competition,
        entry,
        payment,
        acceptedTotal,
        withdrawing,
        lines,
        payments,
        remind,
        today,
    }: {
        competition: CompetitionHeader;
        entry: {
            id: string;
            title: string;
            /** What they put on a payment */
            reference: string;
            status: OnlineEntryStatus;
            accounts: { id: number; name: string; email: string }[];
            /** Null when they can't open it */
            reviewUrl: string | null;
        };
        payment: EntryBalance;
        /** Null when nothing is accepted */
        acceptedTotal: number | null;
        /** Withdrawn, and still to be taken out of the competition */
        withdrawing: boolean;
        lines: PriceLine[];
        payments: { id: number; amount: number; paidOn: string; note: string | null; recorded: string; reversed: string | null }[];
        /** asks: there's something left to ask for. `now` is false at night */
        remind: { people: number; last: string | null; now: boolean; asks: boolean };
        today: string;
    } = $props();

    const target = $derived({ comp: competition.id, entry: entry.id });
    let processing = $state(false);
    const during = { preserveScroll: true, onStart: () => (processing = true), onFinish: () => (processing = false) };

    let dialog = $state<HTMLDialogElement>()!;
    let opened = $state(0);

    let refunding = $state(false);

    function open(refund: boolean) {
        refunding = refund;
        opened++;
        dialog.showModal();
    }

    function changed(errors: Record<string, string>) {
        if (!errors.balance) return;
        dialog.close();
        toastError("Not recorded", errors.balance);
    }

    function markPaid() {
        router.post(store(target), { balance: payment.balance }, { ...during, onError: changed });
    }

    const describe = (amount: number) => `${money(Math.abs(amount))} ${amount < 0 ? "refund" : "payment"}`;

    async function undo(made: (typeof payments)[number]) {
        const ok = await confirm({
            title: `Reverse this ${describe(made.amount)}?`,
            description: `It stops counting ${made.amount < 0 ? "against" : "towards"} what they've paid, but stays on the list as reversed.`,
            confirmLabel: "Reverse",
            confirmVariant: "danger",
        });
        if (ok) router.post(reverse({ ...target, payment: made.id }), {}, { ...during, onError: (errors) => toastError("Not reversed", errors.payment) });
    }

    function sendReminder() {
        router.post(remindRoute(target), {}, { ...during, onError: (errors) => toastError("Not sent", errors.remind) });
    }

    const heading = "mb-3 text-lg font-extrabold uppercase";
    const muted = "text-[0.9375rem]/[1.6] text-v2-muted";
</script>

<svelte:head>
    <title>{entry.title} - Finance - {competition.name} - Scoring.Events</title>
</svelte:head>

<PageHeading back={{ href: finance(competition.id).url, label: "Finance" }} title={entry.title} lead="Payment reference {entry.reference}">
    {#snippet badges()}<PaymentBadge status={payment.status} />{/snippet}
</PageHeading>

<SidebarPage sticky>
    <div class="flex flex-col gap-3">
        {#if withdrawing}
            <Alert tone="warning" title="They've withdrawn">They'll owe nothing once the withdrawal is accepted.</Alert>
        {:else if entry.status === "sent" && acceptedTotal === null}
            <Alert tone="info" title="Not accepted yet">You can record a payment now. It still counts once the entry is accepted.</Alert>
        {:else if entry.status === "sent" && acceptedTotal !== payment.total}
            <Alert tone="info" title="Changes not accepted yet">This is what their latest version comes to. The one you accepted was {money(acceptedTotal ?? 0)}.</Alert>
        {:else if entry.status === "sent_back" && acceptedTotal === null}
            <Alert tone="info" title="Sent back">This may change when they send it again.</Alert>
        {/if}
        {#if payment.balance < 0}
            <Alert tone="warning" title="Overpaid by {money(-payment.balance)}">
                {entry.status === "declined" || entry.status === "withdrawn" ? "They don't owe anything for this entry now. " : ""}Once you've paid it back, record the refund here.
            </Alert>
        {/if}
    </div>

    <section class="mt-8 first:mt-0" aria-labelledby="fe-lines">
        <h3 id="fe-lines" class={heading}>What it comes to</h3>
        {#if lines.length > 0}<PriceLines {lines} />{:else}<p class={muted}>There's nothing to pay.</p>{/if}
        <dl class="mt-3 grid grid-cols-[1fr_auto] gap-x-4 gap-y-1 text-[0.9375rem] tabular-nums">
            <dt class="text-v2-muted">Paid</dt>
            <dd class="text-right font-semibold">{money(payment.paid)}</dd>
            <dt class="text-v2-muted">{payment.balance < 0 ? "Overpaid" : "Left to pay"}</dt>
            <dd class="text-right font-extrabold">{money(Math.abs(payment.balance))}</dd>
        </dl>
    </section>

    <section class="mt-8" aria-labelledby="fe-payments">
        <h3 id="fe-payments" class={heading}>Payments</h3>
        {#if payments.length > 0}
            <ul class="border-b border-v2-border">
                {#each payments as made (made.id)}
                    <li class="flex items-start justify-between gap-4 border-t border-v2-border py-3">
                        <div class="min-w-0">
                            <p class="font-bold tabular-nums">
                                {#if made.reversed}
                                    <s class="text-v2-muted">{money(Math.abs(made.amount))}</s> <span class="v2-badge ml-1">Reversed</span>
                                {:else}
                                    {money(Math.abs(made.amount))}
                                {/if}
                                {#if made.amount < 0}<span class="v2-badge ml-1">Refund</span>{/if}
                                <span class="ml-1 font-normal text-v2-muted">{shortDate(made.paidOn)}</span>
                            </p>
                            {#if made.note}<p class="text-[0.9375rem] wrap-anywhere">{made.note}</p>{/if}
                            <p class="text-sm wrap-anywhere text-v2-muted">Recorded {made.recorded}</p>
                            {#if made.reversed}<p class="text-sm wrap-anywhere text-v2-muted">Reversed {made.reversed}</p>{/if}
                        </div>
                        {#if !made.reversed}
                            <button type="button" class="v2-btn v2-btn-sm shrink-0" disabled={processing} aria-label="Reverse the {describe(made.amount)}" onclick={() => undo(made)}>Reverse</button>
                        {/if}
                    </li>
                {/each}
            </ul>
        {:else}
            <p class={muted}>None recorded.</p>
        {/if}
    </section>

    {#snippet sidebar()}
        <section aria-labelledby="fe-record">
            <h3 id="fe-record" class={heading}>Record a payment</h3>
            <div class="flex flex-col gap-2">
                {#if payment.balance > 0}
                    <button type="button" class="v2-btn v2-btn-primary" disabled={processing} onclick={markPaid}>Mark {money(payment.balance)} as paid</button>
                {/if}
                <button type="button" class="v2-btn" disabled={processing} onclick={() => open(false)}>{payment.balance > 0 ? "Part paid…" : "Record another payment…"}</button>
                {#if payment.paid > 0}
                    <button type="button" class="v2-btn" disabled={processing} onclick={() => open(true)}>Record refund…</button>
                {/if}
            </div>
        </section>
        {#if remind.asks}
            <section class="mt-8" aria-labelledby="fe-remind">
                <h3 id="fe-remind" class={heading}>Remind</h3>
                <button type="button" class="v2-btn w-full" disabled={processing || !remind.now || remind.people === 0} onclick={sendReminder}>Remind about payment</button>
                <p class="mt-2 text-sm text-v2-muted">
                    {#if remind.last}Last reminded {remind.last}.{/if}
                    {#if !remind.now}
                        Reminders can be sent from 09:00 to 20:00, UK time.
                    {:else if remind.people === 0}
                        They can't be emailed now: they were reminded in the last 3 days, or have turned reminders off.
                    {/if}
                </p>
            </section>
        {/if}
        <section class="mt-8" aria-labelledby="fe-from">
            <h3 id="fe-from" class={heading}>{entry.accounts.length > 1 ? "Managed by" : "Sent by"}</h3>
            {#each entry.accounts as account (account.id)}
                <p class="mt-3 font-semibold wrap-anywhere first-of-type:mt-0">{account.name}</p>
                <a href="mailto:{account.email}" class="v2-link text-sm wrap-anywhere">{account.email}</a>
            {/each}
            {#if entry.reviewUrl}<p class="mt-3"><Link href={entry.reviewUrl} class="v2-link text-sm">View the entry</Link></p>{/if}
        </section>
    {/snippet}
</SidebarPage>

<dialog bind:this={dialog} class="v2-modal" aria-labelledby="fe-part-title" onclick={closeOnBackdrop}>
    <h2 id="fe-part-title">{refunding ? "Record a refund" : "Record a payment"}</h2>
    {#if refunding}<p>Money you've given back to them. We don't send it for you. They've paid {money(payment.paid)}.</p>{/if}
    {#key opened}
        <Form
            action={(refunding ? storeRefund : store)(target)}
            options={{ preserveScroll: true, preserveState: true }}
            transform={(data) => ({ ...data, ...(refunding ? { paid: payment.paid } : { balance: payment.balance }) })}
            onSuccess={() => dialog.close()}
            onError={changed}
        >
            {#snippet children({ errors, processing: saving })}
                <div class="mt-5 grid gap-4 *:mt-0 sm:grid-cols-2">
                    <Field id="fe-amount" name="amount" label="Amount" inputmode="decimal" placeholder="0.00" value={refunding && payment.balance < 0 ? (Math.min(-payment.balance, payment.paid) / 100).toFixed(2) : ""} required autocomplete="off" hint="In pounds." error={errors.amount} />
                    <Field id="fe-paid_on" name="paid_on" type="date" label={refunding ? "Refunded on" : "Paid on"} value={today} max={today} required error={errors.paid_on} />
                </div>
                <div class="mt-4">
                    <Field id="fe-note" name="note" label="Note (optional)" maxlength={200} autocomplete="off" placeholder="Bank transfer" hint="Only people with access to Finance see this." error={errors.note} />
                </div>
                <div class="mt-6 flex flex-wrap justify-end gap-2">
                    <button type="button" class="v2-btn" onclick={() => dialog.close()}>Cancel</button>
                    <button type="submit" class="v2-btn v2-btn-primary" disabled={saving}>{refunding ? "Record refund" : "Record payment"}</button>
                </div>
            {/snippet}
        </Form>
    {/key}
</dialog>
