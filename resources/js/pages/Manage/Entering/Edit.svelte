<!--
    An Online entry (manage.my_entries.show): filled in and sent by whoever's entering, saving as they go. Once
    it's sent it's a summary to read, with an Edit button until it can't be changed. Also an Organiser's preview of their Entry form, which keeps nothing.
-->
<script lang="ts">
    import { destroy, removeNames, revert, send, update, withdraw } from "@/actions/App/Http/Controllers/Manage/MyEntriesController";
    import { confirm } from "@/lib/confirm";
    import { shortDate } from "@/lib/dates";
    import { money } from "@/lib/money";
    import { toastError, toastSuccess } from "@/lib/toast.svelte";
    import Alert from "@/manage/components/Alert.svelte";
    import UnsavedChanges from "@/manage/components/UnsavedChanges.svelte";
    import EntryItemFields from "@/manage/entries/EntryItemFields.svelte";
    import EntryPeople, { type People } from "@/manage/entries/EntryPeople.svelte";
    import EntryListDialog from "@/manage/entries/EntryListDialog.svelte";
    import EntryItemList from "@/manage/entries/EntryItemList.svelte";
    import { countCompetitors, editable, emptyTeams, focusField, focusName, KIND_LABEL, newId, newItem } from "@/manage/entries/items";
    import OnlineEntryBadge from "@/manage/entries/OnlineEntryBadge.svelte";
    import PaymentBadge from "@/manage/entries/PaymentBadge.svelte";
    import PriceLines from "@/manage/entries/PriceLines.svelte";
    import QuestionFields from "@/manage/entries/QuestionFields.svelte";
    import { answerText, hasPrices, priceLines, questionsFor, totalOf } from "@/manage/entries/questions";
    import type { Answers, EntryBalance, EntryFormShape, EntryItem, EntryQuestion, OnlineEntryStatus, PriceLine } from "@/manage/types";
    import { entry_form } from "@/routes/manage/competitions";
    import { index } from "@/routes/manage/my_entries";
    import { HttpResponseError } from "@inertiajs/core";
    import { Link, router, useHttp } from "@inertiajs/svelte";
    import { onDestroy, tick } from "svelte";

    let {
        competition,
        form,
        entry,
        items: saved,
        answers: savedAnswers,
        sent,
        payment,
        copied,
        people,
        remindersUrl,
        preview,
    }: {
        competition: { id: number; name: string; when: string; where: string; url: string };
        form: EntryFormShape;
        entry: {
            id: string;
            /** To put on a payment for it. Made up in a preview */
            reference: string;
            /** Which draft this is, to notice one saved somewhere else since */
            version: string;
            /** A helper can't delete it or take the names out */
            isOwner: boolean;
            /** Who last sent it. Null when it could only be them */
            sentBy: string | null;
            status: OnlineEntryStatus;
            /** From the Organiser, with their last decision */
            note: string | null;
            /** An earlier version is accepted, and stands until a change to it is */
            inCompetition: boolean;
            canEdit: boolean;
            canWithdraw: boolean;
            /** By an Organiser, after entries closed, until they send it again or withdraw */
            changesAllowed: boolean;
            /** The competition is */
            over: boolean;
            /** Nothing can be done with it after that */
            namesRemoved: boolean;
            answersDeleted: boolean;
            canRemoveNames: boolean;
            unsentChanges: boolean;
            sentAt: string | null;
        };
        items: EntryItem[];
        /** For the whole entry. PHP sends none as [] */
        answers: Answers;
        /** What was last sent, as it was asked and priced then. Null when nothing has been */
        sent: { questions: EntryQuestion[]; prices: PriceLine[] } | null;
        /** What they last sent comes to, and what the Organiser has recorded as paid. Null when there's nothing to say */
        payment: (EntryBalance & { accepted: boolean; payments: { id: number; /** Below nothing for a refund */ amount: number; paidOn: string }[] }) | null;
        /** Just made from a past entry, with what didn't carry over. Gone on the next visit */
        copied: { lost: string[] } | null;
        /** Who can change it. Null in a preview */
        people: People | null;
        /** Null in a preview */
        remindersUrl: string | null;
        preview: boolean;
    } = $props();

    // The page's own copy: the props that come back from a save shouldn't undo typing since
    // svelte-ignore state_referenced_locally
    let items = $state(editable(saved));
    // svelte-ignore state_referenced_locally
    let answers = $state<Answers>({ ...savedAnswers });
    let errors = $state<Record<string, string>>({});
    let confirmed = $state(false);
    let sending = $state(false);

    // Saving as they go: a second after the last change, one save at a time, and again if more has changed since

    // svelte-ignore state_referenced_locally
    let savedText = $state(JSON.stringify([editable(saved), { ...savedAnswers }]));
    const text = $derived(JSON.stringify([items, answers]));
    // Someone else, or another tab, has saved over what this page started from: nothing more is saved from here
    let conflict = $state(false);
    const dirty = $derived(!preview && !conflict && entry.canEdit && text !== savedText);
    let changed = $state(false);
    let failed = $state(false);

    // This page's own id, so its own saves aren't taken for someone else's
    const editor = newId();
    // The draft this page's copy came from. Not entry.version, which also comes back from things that leave the copy as it is
    // svelte-ignore state_referenced_locally
    let version = entry.version;

    const http = useHttp().transform(() => ({ items: $state.snapshot(items), answers: $state.snapshot(answers), version, editor }));
    let saving = false;
    let timer: ReturnType<typeof setTimeout> | undefined;

    $effect(() => {
        text; // each change starts the wait again
        if (!dirty) return;
        changed = true;
        clearTimeout(timer);
        timer = setTimeout(save, 1000);
    });

    onDestroy(() => clearTimeout(timer));

    async function save() {
        // sending carries everything itself, and a save already going is followed by another
        if (saving || sending || !dirty) return;

        const sent = text;
        saving = true;
        try {
            await http.put(update(entry.id).url);
            savedText = sent;
            failed = false;
        } catch (error) {
            if (error instanceof HttpResponseError && error.response.status === 409) return showConflict();
            failed = true;
        } finally {
            saving = false;
        }

        if (dirty) {
            clearTimeout(timer);
            timer = setTimeout(save, failed ? 5000 : 1000);
        }
    }

    async function showConflict() {
        conflict = true;
        const ok = await confirm({
            title: "This entry has been changed somewhere else",
            description: "Someone else on it, or another tab, has saved changes since you opened it. Reload to see them. Anything you've just changed here isn't saved.",
            confirmLabel: "Reload",
            cancelLabel: "Not yet",
        });
        if (ok) location.reload();
    }

    const saveState = $derived(conflict ? "Not saved. Reload to carry on." : failed ? "Not saved. Trying again…" : dirty ? "Saving…" : changed ? "Saved" : "");
    const hasUnsent = $derived(entry.sentAt !== null && entry.status !== "withdrawn" && (changed || entry.unsentChanges));

    // What it comes to now. The server works it out again, and won't take it if they don't agree
    const prices = $derived(priceLines(form, items, answers));
    const total = $derived(totalOf(prices));
    // A summary of what was sent says what was asked and charged then
    const asSent = $derived(sent !== null && !hasUnsent && entry.status !== "withdrawn");
    const summaryForm = $derived(asSent && sent && !entry.answersDeleted ? { ...form, questions: sent.questions } : form);
    const summaryPrices = $derived(asSent && sent ? sent.prices : prices);
    const entryQuestions = $derived(questionsFor(form.questions, "entry"));
    const entryAnswers = $derived(
        questionsFor(summaryForm.questions, "entry")
            .map((question) => ({ label: question.label, answer: answerText(question, answers[question.id]) }))
            .filter(({ answer }) => answer),
    );

    // Once it's sent it's a summary, until they choose to edit it. One with something still to send opens ready to
    const toFinish = () => entry.status === "draft" || entry.status === "sent_back" || hasUnsent;
    let editing = $state(toFinish());

    function edit() {
        editing = true;
        if (items[0]) focusName(items[0]);
    }

    /** Back to the summary, unless there's something still to send */
    async function stopEditing() {
        editing = toFinish();
        if (editing) return;
        await tick();
        document.getElementById("summary")?.focus({ preventScroll: true });
    }

    // A big club would be a lot of scrolling
    const foldTeams = $derived(countCompetitors(items) > 20);

    function addItem() {
        const added = newItem(form.levels[0]);
        items.push(added);
        focusName(added);
    }

    /** From Enter in a name. Someone entering only themselves doesn't get another to fill in */
    function next(i: number) {
        if (i + 1 < items.length) focusName(items[i + 1]);
        else if (items.length > 1) addItem();
    }

    let listDialog = $state<EntryListDialog>()!;

    /** Into the draft, which saves as if it had been typed */
    function useList(found: EntryItem[]) {
        items = editable(found);
        errors = {};
        toastSuccess("List added", "Check it, then send your entry.");
    }

    async function showErrors(found: Record<string, string>) {
        if (found.changed) return showConflict();
        errors = found;
        const count = Object.keys(found).length;
        toastError("Not sent yet", count === 1 ? "There's something to put right." : `There are ${count} things to put right.`);
        await focusField(Object.keys(found)[0].replaceAll(".", "-"));
    }

    async function submit() {
        if (preview || sending || conflict) return;

        // names can come later, but it's easy to miss one. Not when it wouldn't be sent anyway
        const empty = emptyTeams(form, items);
        if (confirmed && empty.length > 0 && empty.every((team) => team.name.trim())) {
            const ok = await confirm({
                title: empty.length === 1 ? `${empty[0].name} has no competitors` : `${empty.length} teams have no competitors`,
                description:
                    (empty.length === 1 ? "" : `${empty.map((team) => team.name).join(", ")}. `) +
                    (form.closes && form.status === "open" ? `You can add them until ${form.closes} (UK time), then send it again.` : "Add them before you send it if you know who's in it."),
                confirmLabel: "Send anyway",
                cancelLabel: "Go back",
            });
            if (!ok) return;
        }

        clearTimeout(timer);
        const submitted = text;
        router.post(
            send(entry.id),
            { items: $state.snapshot(items), answers: $state.snapshot(answers), confirmed, total, version, editor },
            {
                onStart: () => (sending = true),
                onSuccess: () => {
                    savedText = submitted;
                    version = entry.version;
                    errors = {};
                    changed = text !== submitted; // typed while it was sending
                    confirmed = false;
                    stopEditing();
                },
                onError: showErrors,
                onFinish: () => {
                    sending = false;
                    // anything it didn't take is still a draft to save
                    if (dirty) timer = setTimeout(save, 1000);
                },
            },
        );
    }

    async function withdrawEntry() {
        const ok = await confirm({
            title: "Withdraw your entry?",
            description:
                entry.status === "accepted"
                    ? "The Organiser will be told you no longer want to take part."
                    : "The Organiser won't be able to accept it. You can send it again until entries close.",
            confirmLabel: "Withdraw",
            confirmVariant: "danger",
        });
        if (ok) router.post(withdraw(entry.id), {}, { onSuccess: stopEditing });
    }

    async function removeAllNames() {
        const ok = await confirm({
            title: "Remove competitors' names?",
            description:
                (entry.status === "sent" ? "The Organiser hasn't reviewed what you last sent, and won't be able to after this. " : "") +
                "They're taken out of this entry for you and the Organiser. The competition's results don't change. It can't be undone.",
            confirmLabel: "Remove names",
            confirmVariant: "danger",
        });
        // the page has its own copy of the items, so start it again with the names gone
        if (ok) router.post(removeNames(entry.id), {}, { onSuccess: () => (items = editable(saved)) });
    }

    async function discard() {
        const ok = await confirm({
            title: "Discard your changes?",
            description: "This goes back to what you last sent.",
            confirmLabel: "Discard changes",
            confirmVariant: "danger",
        });
        if (!ok) return;
        clearTimeout(timer);
        sending = true; // no saving the old text over it
        router.post(
            revert(entry.id),
            {},
            {
                onSuccess: () => {
                    items = editable(saved);
                    answers = { ...savedAnswers };
                    savedText = JSON.stringify([items, answers]);
                    version = entry.version;
                    errors = {};
                    changed = false;
                    confirmed = false;
                    stopEditing();
                },
                onFinish: () => (sending = false),
            },
        );
    }

    async function deleteDraft() {
        const ok = await confirm({
            title: "Delete this draft?",
            description: "It hasn't been sent, so the Organiser won't know about it. It can't be undone.",
            confirmLabel: "Delete draft",
            confirmVariant: "danger",
        });
        if (!ok) return;
        clearTimeout(timer);
        router.delete(destroy(entry.id));
    }
</script>

<svelte:head>
    <title>{preview ? "Preview" : "Your entry"} - {competition.name} - Scoring.Events</title>
</svelte:head>

<UnsavedChanges {dirty} />

{#snippet contact(why: string)}
    Contact the Organiser {why}{#if form.contact}, at <a href="mailto:{form.contact}" class="v2-link-inline wrap-anywhere">{form.contact}</a>{/if}.
{/snippet}

{#snippet howToPay()}
    {#if form.howToPay}
        <p class="mt-3 text-[0.9375rem]/[1.6] wrap-anywhere whitespace-pre-line text-v2-muted">{form.howToPay}</p>
        <p class="mt-2 text-[0.9375rem]/[1.6] text-v2-muted">Use the reference <strong class="text-v2-ink">{entry.reference}</strong> when you pay, so the Organiser can tell it's yours.</p>
    {/if}
{/snippet}

<div class="mx-auto max-w-2xl">
    <Link href={preview ? entry_form(competition.id) : index()} class="v2-link-muted text-sm">← {preview ? "Entry form" : "My entries"}</Link>
    <div class="mt-3 flex flex-wrap items-center gap-x-3 gap-y-2">
        <h1 class="text-[1.75rem] leading-[1.1] font-extrabold wrap-anywhere uppercase">{competition.name}</h1>
        {#if !preview}<OnlineEntryBadge status={entry.status} />{/if}
    </div>
    <p class="mt-2 text-v2-muted">
        {shortDate(competition.when)} · {competition.where}
        {#if !preview}· <a href={competition.url} class="v2-link-inline">About entering</a>{/if}
        {#if form.contact}· <a href="mailto:{form.contact}" class="v2-link-inline">Email the Organiser</a>{/if}
        {#if remindersUrl}· <a href={remindersUrl} class="v2-link-inline">Reminder emails</a>{/if}
    </p>

    <div class="mt-5 flex flex-col gap-3">
        {#if preview}
            <Alert tone="info" title="Preview">This is what people fill in. Nothing you type here is kept.</Alert>
        {:else}
            {#if copied}
                {#if copied.lost.length > 0}
                    <Alert tone="warning" title="Copied, but check it">
                        This didn't carry over:
                        <ul class="mt-1 list-disc pl-5">
                            {#each copied.lost as lost (lost)}<li class="wrap-anywhere">{lost}</li>{/each}
                        </ul>
                    </Alert>
                {:else}
                    <Alert tone="success" title="Copied">Check it's still right, then send it.</Alert>
                {/if}
            {/if}
            {#if entry.namesRemoved}
                <Alert tone="info" title="Names removed">You've removed the competitors' names, so this entry can't be changed or reviewed any more.</Alert>
            {:else if entry.status === "sent_back"}
                <Alert tone="warning" title="The Organiser asked for changes">{entry.note ?? "Change your entry, then send it again."}</Alert>
            {:else if entry.status === "sent"}
                <Alert tone="success" title="Sent {entry.sentAt}{entry.sentBy ? ` by ${entry.sentBy}` : ''}">
                    {entry.inCompetition
                        ? "What the Organiser accepted before stands until they accept this."
                        : "You're not in the competition until the Organiser accepts it."}
                </Alert>
            {:else if entry.status === "accepted"}
                <Alert tone="success" title="Accepted">You're in the competition.</Alert>
                {#if entry.changesAllowed}
                    <Alert tone="info" title="You can change your entry">
                        The Organiser is letting you change it and send it again{entry.canWithdraw ? ", or withdraw it" : ""}. What was accepted stands until they accept your changes.
                        {#if entry.note}<p class="mt-2 wrap-anywhere whitespace-pre-line">{entry.note}</p>{/if}
                    </Alert>
                {:else if entry.note}<Alert tone="warning" title="Your last changes were declined">{entry.note}</Alert>{/if}
            {:else if entry.status === "declined"}
                <Alert tone="danger" title="Declined">{entry.note ?? ""} {@render contact("if you have questions")}</Alert>
            {:else if entry.status === "withdrawn"}
                <Alert tone="info" title="Withdrawn">{entry.inCompetition ? "The Organiser still has to take it out of the competition. " : ""}{entry.canEdit ? "You can send it again until entries close." : ""}</Alert>
            {/if}
            {#if hasUnsent && entry.canEdit}
                <Alert tone="warning" title={people && people.accounts.length > 1 ? "There are changes that haven't been sent" : "You have changes you haven't sent"}>What you last sent still stands until you do.</Alert>
            {/if}
            {#if !entry.canEdit && !entry.namesRemoved && !entry.answersDeleted && entry.status !== "declined"}
                <Alert tone="info">
                    {#if form.status === "closed" && !entry.over && (entry.status === "accepted" || entry.status === "sent")}
                        Entries have closed, but the Organiser can still let you change {entry.status === "accepted" ? "or withdraw " : ""}this. {@render contact("to ask")}
                    {:else}
                        Entries aren't open, so this can't be changed. {@render contact("about changes")}
                    {/if}
                </Alert>
            {/if}
        {/if}
    </div>

    {#if entry.canEdit && editing}
        <!-- Send is a plain button, so Enter in a field can't send it half filled in -->
        <form class="mt-8" onsubmit={(event) => event.preventDefault()} novalidate>
            {#if !preview}
                <div class="mb-4 flex flex-wrap items-center gap-x-4 gap-y-2">
                    <button type="button" class="v2-btn v2-btn-sm" onclick={() => listDialog.open()}>Paste a list or CSV</button>
                    <span class="text-sm text-v2-muted">Quicker if you have everyone in a spreadsheet.</span>
                </div>
            {/if}
            <div class="flex flex-col gap-4">
                {#each items as item, i (item.id)}
                    <EntryItemFields
                        {item}
                        {form}
                        {errors}
                        number={i + 1}
                        {foldTeams}
                        onremove={item.kind !== "club" && items.length > 1 ? () => items.splice(i, 1) : undefined}
                        onnext={() => next(i)}
                    />
                {/each}
            </div>
            {#if errors.items}<p class="v2-error mt-3" role="alert">{errors.items}</p>{/if}
            {#if form.levels[0] !== "club"}
                <button type="button" id="items" class="v2-btn mt-4" onclick={addItem}>Add {KIND_LABEL[form.levels[0]].toLowerCase()}</button>
            {/if}

            {#if entryQuestions.length > 0}
                <section class="mt-10" aria-labelledby="questions">
                    <h2 id="questions" class="mb-4 text-lg font-extrabold uppercase">Your entry</h2>
                    <div class="grid gap-4 *:mt-0 sm:grid-cols-2">
                        <QuestionFields id="entry" questions={entryQuestions} {answers} {errors} />
                    </div>
                </section>
            {/if}

            {#if hasPrices(form) || errors.total}
                <section class="mt-10" aria-labelledby="price">
                    <h2 id="price" class="mb-2 text-lg font-extrabold uppercase">What it comes to</h2>
                    <PriceLines lines={prices} />
                    {@render howToPay()}
                    {#if errors.total}<p id="total" tabindex="-1" class="v2-error mt-3 outline-none" role="alert">{errors.total}</p>{/if}
                </section>
            {/if}

            <div class="mt-10 border-t border-v2-border pt-6">
                {#if form.questions.length > 0}
                    <p class="mb-4 text-sm text-v2-muted">
                        Only you and the competition's Organisers can see your answers. They're deleted on {form.answersDeletedOn}.
                    </p>
                {/if}
                <label class="v2-check items-start">
                    <input id="confirmed" type="checkbox" bind:checked={confirmed} class="mt-[0.2rem] shrink-0" aria-describedby={errors.confirmed ? "confirmed-error" : undefined} />
                    <span>
                        Everyone named here knows I'm sharing their details, and that their names are published with the results. For
                        anyone under 18, a parent or guardian has agreed.
                    </span>
                </label>
                {#if errors.confirmed}<p id="confirmed-error" class="v2-error mt-2" role="alert">{errors.confirmed}</p>{/if}

                <div class="mt-6 flex flex-wrap items-center gap-4">
                    <button type="button" class="v2-btn v2-btn-primary" disabled={preview || sending || conflict} onclick={submit}>{entry.sentAt ? "Send again" : "Send entry"}</button>
                    {#if !toFinish()}<button type="button" class="v2-btn" disabled={sending} onclick={() => { errors = {}; confirmed = false; stopEditing(); }}>Cancel</button>{/if}
                    <span class="text-sm font-semibold text-v2-muted" role="status">{saveState}</span>
                </div>
                {#if form.closes && form.status === "open"}<p class="mt-3 text-sm text-v2-muted">You can change it until {form.closes} (UK time).</p>{/if}
            </div>
        </form>
    {:else}
        <section class="mt-8" aria-labelledby="summary">
            <div class="mb-3 flex flex-wrap items-center justify-between gap-3">
                <h2 id="summary" tabindex="-1" class="text-lg font-extrabold uppercase outline-none">Your entry</h2>
                {#if entry.canEdit}<button type="button" class="v2-btn v2-btn-sm" onclick={edit}>Edit entry</button>{/if}
            </div>
            <EntryItemList {items} form={summaryForm} />
            {#if entryAnswers.length > 0}
                <dl class="mt-4 grid gap-x-4 gap-y-1 text-[0.9375rem] sm:grid-cols-[auto_1fr]">
                    {#each entryAnswers as { label, answer }, i (i)}
                        <dt class="wrap-anywhere text-v2-muted">{label}</dt>
                        <dd class="font-semibold wrap-anywhere max-sm:mb-2">{answer}</dd>
                    {/each}
                </dl>
            {/if}
            {#if entry.answersDeleted}<p class="mt-3 text-sm text-v2-muted">Answers to the Organiser's questions have been deleted.</p>{/if}
            {#if summaryPrices.length > 0}
                <div class="mt-6"><PriceLines lines={summaryPrices} /></div>
                {@render howToPay()}
            {/if}
            {#if entry.canEdit && form.closes && form.status === "open"}
                <p class="mt-3 text-sm text-v2-muted">You can edit it and send it again until {form.closes} (UK time).</p>
            {/if}
        </section>
    {/if}

    {#if payment}
        <section class="mt-10" aria-labelledby="payment">
            <div class="mb-2 flex flex-wrap items-center gap-3">
                <h2 id="payment" class="text-lg font-extrabold uppercase">Payment</h2>
                <PaymentBadge status={payment.status} />
            </div>
            <dl class="grid grid-cols-[1fr_auto] gap-x-4 gap-y-1 text-[0.9375rem] tabular-nums">
                <dt class="text-v2-muted">What you last sent comes to</dt>
                <dd class="text-right font-semibold">{money(payment.total)}</dd>
                {#each payment.payments as made (made.id)}
                    <dt class="text-v2-muted">{made.amount < 0 ? "Refunded" : "Paid"} {shortDate(made.paidOn)}</dt>
                    <dd class="text-right font-semibold">{money(made.amount)}</dd>
                {/each}
                <dt class="font-extrabold">{payment.balance < 0 ? "Overpaid" : "Left to pay"}</dt>
                <dd class="text-right font-extrabold">{money(Math.abs(payment.balance))}</dd>
                {#if payment.balance > 0}
                    <dt class="text-v2-muted">Payment reference</dt>
                    <dd class="text-right font-semibold">{entry.reference}</dd>
                {/if}
            </dl>
            <p class="mt-2 text-sm text-v2-muted">
                {#if payment.balance > 0 && form.payBy}Pay by {shortDate(form.payBy)}.{/if}
                {#if payment.balance > 0 && !payment.accepted}Your entry hasn't been accepted yet, and paying doesn't guarantee a place.{/if}
                {#if payment.balance < 0}
                    {@render contact("about getting it back")}
                {:else}
                    The Organiser records payments, so a recent one may not show yet.
                {/if}
            </p>
        </section>
    {/if}

    {#if people}<EntryPeople entry={entry.id} {people} />{/if}

    {#if !preview}
        <div class="mt-8 flex flex-wrap gap-2">
            {#if hasUnsent && entry.canEdit}
                <button type="button" class="v2-btn v2-btn-sm" onclick={discard}>Discard changes</button>
            {/if}
            {#if entry.canWithdraw}
                <button type="button" class="v2-btn v2-btn-sm v2-btn-ghost text-v2-danger-text" onclick={withdrawEntry}>Withdraw entry</button>
            {/if}
            {#if entry.canRemoveNames}
                <button type="button" class="v2-btn v2-btn-sm" onclick={removeAllNames}>Remove competitors' names</button>
            {/if}
            {#if entry.status === "draft" && entry.isOwner}
                <button type="button" class="v2-btn v2-btn-sm v2-btn-ghost text-v2-danger-text" onclick={deleteDraft}>Delete draft</button>
            {/if}
        </div>
    {/if}
</div>

{#if conflict}
    <div class="fixed inset-x-0 bottom-0 z-10 border-t border-v2-border bg-v2-card p-3">
        <div class="mx-auto flex max-w-2xl flex-wrap items-center justify-between gap-3">
            <p class="text-sm font-semibold">This entry has been changed somewhere else. Nothing here is being saved.</p>
            <button type="button" class="v2-btn v2-btn-sm" onclick={() => location.reload()}>Reload</button>
        </div>
    </div>
{/if}

{#if entry.canEdit && !preview}
    <EntryListDialog bind:this={listDialog} entry={entry.id} {form} {items} onuse={useList} />
{/if}
