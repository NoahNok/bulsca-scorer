<!--
    One Online entry for an Organiser to review (manage.competitions.online_entries.show), under Entries &
    Leagues in CompetitionLayout: what's in it and what changed since it was last accepted, anything only the
    Organiser can decide, and beside it accepting, sending back or declining it. Each decision names the
    version on the page, so one sent since is never decided on unseen.
-->
<script lang="ts">
    import { money } from "@/lib/money";
    import { plural } from "@/lib/plural";
    import { toastError, toastSuccess } from "@/lib/toast.svelte";
    import Alert from "@/manage/components/Alert.svelte";
    import PageHeading from "@/manage/components/PageHeading.svelte";
    import SidebarPage from "@/manage/components/SidebarPage.svelte";
    import OnlineEntryBadge from "@/manage/entries/OnlineEntryBadge.svelte";
    import PaymentBadge from "@/manage/entries/PaymentBadge.svelte";
    import PriceLines from "@/manage/entries/PriceLines.svelte";
    import ReviewItems from "@/manage/entries/ReviewItems.svelte";
    import type { CompetitionHeader, EntryBalance, OnlineEntryStatus, PriceLine, ReviewItem } from "@/manage/types";
    import { closeOnBackdrop } from "@/manage/ui";
    import { online_entries } from "@/routes/manage/competitions";
    import { accept, allow_changes, decline, send_back, stop_changes } from "@/routes/manage/competitions/online_entries";
    import { Link, router } from "@inertiajs/svelte";
    import { tick } from "svelte";

    let {
        competition,
        entry,
        items,
        entryAnswers,
        answersDeleted,
        prices,
        payment,
        questions,
        notices,
        overLimits,
        affectsOrders,
        heatsUrl,
        waiting,
    }: {
        competition: CompetitionHeader;
        entry: {
            id: string;
            title: string;
            status: OnlineEntryStatus;
            /** The version being looked at */
            revision: number | null;
            sent: string | null;
            note: string | null;
            needsReview: boolean;
            /** By whoever sent it, once the competition was over. Nothing can be decided after that */
            namesRemoved: boolean;
            inCompetition: boolean;
            /** Accepted, now that entries have closed */
            canAllowChanges: boolean;
            /** They've been let change or withdraw it, and haven't yet */
            changesAllowed: boolean;
            accounts: { id: number; name: string; email: string }[];
        };
        items: ReviewItem[];
        /** For the whole entry, with what's changed since it was last accepted */
        entryAnswers: { given: { label: string; value: string }[]; changes: ReviewItem["changes"] };
        answersDeleted: boolean;
        /** acceptedTotal is null when it's the same, or nothing's been accepted */
        prices: { lines: PriceLine[]; acceptedTotal: number | null };
        /** Null when they can't open Finance */
        payment: (EntryBalance & { url: string }) | null;
        /** `same` is the answer that it's the one already there, when it's clear which */
        questions: { key: string; text: string; same: string | null; options: { value: string; label: string }[] }[];
        notices: string[];
        overLimits: string[];
        affectsOrders: boolean;
        heatsUrl: string | null;
        /** Others to review, and the next of them */
        waiting: { count: number; url: string | null };
    } = $props();

    let answers = $state<Record<string, string>>({});
    let errors = $state<Record<string, string>>({});
    let processing = $state(false);

    const withdrawal = $derived(entry.status === "withdrawn" && entry.needsReview);
    const change = $derived(entry.status === "sent" && entry.inCompetition);

    const existing = $derived(questions.filter((question) => question.same !== null));

    function useExisting() {
        for (const { key, same } of existing) answers[key] = same!;
        const left = questions.filter((question) => !answers[question.key]).length;
        toastSuccess(`Chosen for ${plural(existing.length, "name")}`, left > 0 ? `There ${left === 1 ? "is 1" : `are ${left}`} left to decide.` : "Check them, then accept.");
    }

    let dialog = $state<HTMLDialogElement>()!;
    let deciding = $state<"send_back" | "allow_changes" | "decline">("send_back");
    const ROUTES = { send_back, allow_changes, decline };
    const decision = $derived({ send_back: "Send back", allow_changes: "Allow changes", decline: change ? "Decline changes" : "Decline" }[deciding]);
    let note = $state("");

    function open(decision: typeof deciding) {
        if (deciding !== decision) note = ""; // it was about something else
        deciding = decision;
        errors = {};
        dialog.showModal();
    }

    function post(url: string, data: Record<string, string | Record<string, string>>) {
        router.post(
            url,
            { ...data, revision: entry.revision, status: entry.status },
            {
                // the next entry starts at the top
                preserveScroll: "errors",
                preserveState: "errors",
                onStart: () => (processing = true),
                onFinish: () => (processing = false),
                onError: async (found) => {
                    errors = found;
                    if (found.revision) {
                        dialog.close();
                        answers = {};
                        toastError("This entry has changed", found.revision);
                        return;
                    }
                    const first = questions.findIndex((question) => found[`answers.${question.key}`]);
                    if (first === -1) return;
                    toastError("Not accepted yet", "There's something to decide first.");
                    await tick();
                    document.getElementById(`question-${first}`)?.querySelector("input")?.focus();
                },
            },
        );
    }

    function submitNote(event: SubmitEvent) {
        event.preventDefault();
        post(ROUTES[deciding]({ comp: competition.id, entry: entry.id }).url, { note });
    }

    const heading = "mb-3 text-lg font-extrabold uppercase";
</script>

<svelte:head>
    <title>{entry.title} - Online entries - {competition.name} - Scoring.Events</title>
</svelte:head>

<PageHeading back={{ href: online_entries(competition.id).url, label: "Online entries" }} title={entry.title} lead={entry.sent ? `Sent ${entry.sent}` : undefined}>
    {#snippet badges()}<OnlineEntryBadge status={entry.status} />{/snippet}
</PageHeading>

<SidebarPage sticky>
    <div class="flex flex-col gap-3">
        {#if withdrawal}
            <Alert tone="warning" title="They've withdrawn">Accept this to take the entry out of the competition.</Alert>
        {:else if change}
            <Alert tone="info" title="Changes to an accepted entry">The version you accepted stays in the competition until you accept this one.</Alert>
        {/if}
        {#each notices as notice (notice)}<Alert tone="warning">{notice}</Alert>{/each}
        {#each overLimits as limit (limit)}<Alert tone="warning" title="Over your limit">Accepting this gives you {limit}. You can still accept it.</Alert>{/each}
        {#if affectsOrders}
            <Alert tone="info" title="Heats and SERC order">
                Accepting this won't add anyone to them. {#if heatsUrl}Update them on <a href={heatsUrl} class="v2-link-inline">Heats & Draws</a> after.{/if}
            </Alert>
        {/if}
    </div>

    {#if questions.length > 0}
        <section class="mt-8 first:mt-0" aria-labelledby="oe-decide">
            <h3 id="oe-decide" class={heading}>To decide</h3>
            {#if existing.length > 1}
                <div class="mb-4 flex flex-wrap items-center gap-x-4 gap-y-2">
                    <button type="button" class="v2-btn v2-btn-sm" disabled={processing} onclick={useExisting}>Use the existing ones for all</button>
                    <span class="text-sm text-v2-muted">For {existing.length} names already in the competition.</span>
                </div>
            {/if}
            <div class="flex flex-col gap-4">
                {#each questions as question, i (question.key)}
                    {@const error = errors[`answers.${question.key}`]}
                    <fieldset id="question-{i}" class="rounded-xl border border-v2-border bg-v2-card p-4" aria-describedby={error ? `question-${i}-error` : undefined}>
                        <legend class="sr-only">{question.text}</legend>
                        <p class="font-semibold wrap-anywhere" aria-hidden="true">{question.text}</p>
                        <div class="mt-3 flex flex-col gap-2">
                            {#each question.options as option (option.value)}
                                <label class="v2-check items-start">
                                    <input type="radio" name="question-{i}" value={option.value} bind:group={answers[question.key]} class="mt-[0.2rem] shrink-0" />
                                    <span class="wrap-anywhere">{option.label}</span>
                                </label>
                            {/each}
                        </div>
                        {#if error}<p id="question-{i}-error" class="v2-error mt-2">{error}</p>{/if}
                    </fieldset>
                {/each}
            </div>
        </section>
    {/if}

    <section class="mt-8 first:mt-0" aria-labelledby="oe-contents">
        <h3 id="oe-contents" class={heading}>What they sent</h3>
        <ReviewItems {items} />
        {#if entryAnswers.given.length > 0}
            <dl class="mt-4 grid gap-x-4 gap-y-1 text-[0.9375rem] sm:grid-cols-[auto_1fr]">
                {#each entryAnswers.given as { label, value }, i (i)}
                    <dt class="wrap-anywhere text-v2-muted">{label}</dt>
                    <dd class="font-semibold wrap-anywhere max-sm:mb-2">{value}</dd>
                {/each}
            </dl>
        {/if}
        {#each entryAnswers.changes as change, i (i)}
            <p class="mt-1 text-sm wrap-anywhere">
                <span class="font-semibold">{change.label}:</span>
                <span class="sr-only">was</span> <s class="text-v2-muted">{change.from}</s>
                <span aria-hidden="true">→</span><span class="sr-only">, now</span>
                {change.to}
            </p>
        {/each}
        {#if answersDeleted}<p class="mt-3 text-sm text-v2-muted">Answers to your questions have been deleted.</p>{/if}
    </section>

    {#if prices.lines.length > 0 || prices.acceptedTotal !== null}
        <section class="mt-8" aria-labelledby="oe-prices">
            <h3 id="oe-prices" class={heading}>What it comes to</h3>
            <PriceLines lines={prices.lines} />
            {#if prices.acceptedTotal !== null}<p class="mt-2 text-sm text-v2-muted">It was {money(prices.acceptedTotal)} when you last accepted it.</p>{/if}
        </section>
    {/if}

    {#snippet sidebar()}
        <section aria-labelledby="oe-actions">
            <h3 id="oe-actions" class={heading}>Decide</h3>
            <div class="flex flex-col gap-2">
                {#if entry.namesRemoved}
                    <p class="text-[0.9375rem]/[1.6] text-v2-muted">The competition is over and they've removed the names from this entry. There's nothing to do.</p>
                {:else}
                    {#if entry.needsReview}
                        <button type="button" class="v2-btn v2-btn-primary" disabled={processing} onclick={() => post(accept({ comp: competition.id, entry: entry.id }).url, { answers: $state.snapshot(answers) })}>
                            {withdrawal ? "Remove from competition" : change ? "Accept changes" : "Accept"}
                        </button>
                    {/if}
                    {#if entry.canAllowChanges}
                        <button type="button" class="v2-btn" disabled={processing} onclick={() => open("allow_changes")}>Allow changes…</button>
                    {/if}
                    {#if entry.changesAllowed}
                        <p class="text-[0.9375rem]/[1.6] text-v2-muted">You've let them change or withdraw this. What you accepted stays in the competition until you accept what they send.</p>
                        <button type="button" class="v2-btn" disabled={processing} onclick={() => post(stop_changes({ comp: competition.id, entry: entry.id }).url, {})}>Stop allowing changes</button>
                    {/if}
                    {#if ["sent", "accepted", "declined"].includes(entry.status)}
                        <button type="button" class="v2-btn" disabled={processing} onclick={() => open("send_back")}>Send back…</button>
                    {/if}
                    {#if entry.status === "sent"}
                        <button type="button" class="v2-btn v2-btn-ghost text-v2-danger-text" disabled={processing} onclick={() => open("decline")}>
                            {change ? "Decline changes…" : "Decline…"}
                        </button>
                    {/if}
                    {#if entry.status === "sent_back"}<p class="text-[0.9375rem]/[1.6] text-v2-muted">Waiting for them to change it and send it again.</p>{/if}
                    {#if entry.status === "withdrawn" && !withdrawal}<p class="text-[0.9375rem]/[1.6] text-v2-muted">Withdrawn. There's nothing to do.</p>{/if}
                {/if}
            </div>
        </section>
        {#if waiting.url}
            <p class="mt-4 text-[0.9375rem]">
                <span class="text-v2-muted">{waiting.count} {entry.needsReview ? "more " : ""}to review.</span>
                <Link href={waiting.url} class="v2-link">{entry.needsReview ? "Skip to the next" : "Go to the next"}</Link>
            </p>
        {/if}
        {#if payment && (payment.total > 0 || payment.paid > 0)}
            <section class="mt-8" aria-labelledby="oe-payment">
                <h3 id="oe-payment" class={heading}>Payment</h3>
                <p class="flex flex-wrap items-center gap-2 text-[0.9375rem]"><PaymentBadge status={payment.status} /> {money(payment.paid)} of {money(payment.total)}</p>
                <Link href={payment.url} class="v2-btn v2-btn-sm mt-3">Payments</Link>
            </section>
        {/if}
        {#if entry.note}
            <section class="mt-8" aria-labelledby="oe-note">
                <h3 id="oe-note" class={heading}>Your note</h3>
                <p class="text-[0.9375rem]/[1.6] wrap-anywhere whitespace-pre-line">{entry.note}</p>
            </section>
        {/if}
        <section class="mt-8" aria-labelledby="oe-from">
            <h3 id="oe-from" class={heading}>{entry.accounts.length > 1 ? "Managed by" : "Sent by"}</h3>
            {#each entry.accounts as account (account.id)}
                <p class="mt-3 font-semibold wrap-anywhere first-of-type:mt-0">{account.name}</p>
                <a href="mailto:{account.email}" class="v2-link text-sm wrap-anywhere">{account.email}</a>
            {/each}
        </section>
    {/snippet}
</SidebarPage>

<dialog bind:this={dialog} class="v2-modal" aria-labelledby="oe-note-title" onclick={closeOnBackdrop}>
    <h2 id="oe-note-title">{decision}</h2>
    <p>
        {#if deciding === "send_back"}
            They can change it and send it again, even after entries close.{entry.inCompetition ? " What you accepted stays in the competition." : ""}
        {:else if deciding === "allow_changes"}
            They can change it and send it again, or withdraw it, even though entries have closed. What you accepted stays in the competition until you accept what they send.
        {:else if change}
            The version you accepted stays in the competition.
        {:else}
            They won't be able to change it or send it again, unless you send it back.
        {/if}
    </p>
    <form onsubmit={submitNote}>
        <div class="v2-field mt-5">
            <label for="oe-note-text">{{ send_back: "What needs changing?", allow_changes: "Note (optional)", decline: "Reason (optional)" }[deciding]}</label>
            <textarea
                id="oe-note-text"
                class={["v2-input h-auto w-full py-2", errors.note && "is-invalid"]}
                rows="4"
                maxlength="2000"
                required={deciding === "send_back"}
                aria-describedby={errors.note ? "oe-note-error" : "oe-note-hint"}
                bind:value={note}
            ></textarea>
            <span id="oe-note-hint" class="v2-hint">They'll see this on their entry. {deciding === "allow_changes" ? "The email only says they can change it." : "The email only says there's a decision."}</span>
            {#if errors.note}<span id="oe-note-error" class="v2-error">{errors.note}</span>{/if}
        </div>
        <div class="mt-6 flex flex-wrap justify-end gap-2">
            <button type="button" class="v2-btn" onclick={() => dialog.close()}>Cancel</button>
            <button type="submit" class={["v2-btn", deciding === "decline" ? "v2-btn-danger" : "v2-btn-primary"]} disabled={processing}>
                {decision}
            </button>
        </div>
    </form>
</dialog>
