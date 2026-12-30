<!--
    The Questions on a competition's Entry form (manage.competitions.entry_questions, Organisers only), under the
    Entry form in CompetitionLayout: in the order they're asked, each added and changed in a dialog.
-->
<script lang="ts">
    import { destroy, reorder, store, update } from "@/actions/App/Http/Controllers/Manage/EntryQuestionsController";
    import { confirm } from "@/lib/confirm";
    import { money } from "@/lib/money";
    import Alert from "@/manage/components/Alert.svelte";
    import EmptyState from "@/manage/components/EmptyState.svelte";
    import Field from "@/manage/components/Field.svelte";
    import PageHeading from "@/manage/components/PageHeading.svelte";
    import Switch from "@/manage/components/Switch.svelte";
    import { priceOf, TYPE_LABEL } from "@/manage/entries/questions";
    import type { CompetitionHeader, EntryItem, EntryQuestion } from "@/manage/types";
    import { closeOnBackdrop } from "@/manage/ui";
    import { entry_form } from "@/routes/manage/competitions";
    import { ArrowDown, ArrowUp } from "@lucide/svelte";
    import { Form, router } from "@inertiajs/svelte";
    import { tick } from "svelte";

    /** With its prices in pounds as well, as they're typed */
    type Question = Omit<EntryQuestion, "choices"> & {
        unitPriceInput: string;
        choices: (EntryQuestion["choices"][number] & { priceInput: string })[];
    };

    let {
        competition,
        questions,
        levels,
        sent,
        most,
    }: {
        competition: CompetitionHeader;
        questions: Question[];
        /** The kinds of item this form has */
        levels: EntryItem["kind"][];
        /** Something's been sent, so what a question asks, and who about, is fixed */
        sent: boolean;
        most: number;
    } = $props();

    const SCOPES: { id: Question["scope"]; label: string; about: string }[] = [
        { id: "entry", label: "Once for each entry", about: "Each entry" },
        { id: "team", label: "For each team", about: "Each team" },
        { id: "competitor", label: "For each competitor", about: "Each competitor" },
    ];
    const isAsked = (scope: Question["scope"]) => scope === "entry" || levels.includes(scope);

    function about(question: Question) {
        const prices = question.choices.some((choice) => choice.price) ? "with prices" : priceOf(question);
        return [
            TYPE_LABEL[question.type],
            SCOPES.find((scope) => scope.id === question.scope)?.about,
            question.required ? "Required" : "Optional",
            prices,
        ]
            .filter(Boolean)
            .join(" · ");
    }

    // One dialog, adding (null) or changing one

    let dialog: HTMLDialogElement;
    let editing = $state<Question | null>(null);
    let type = $state<Question["type"]>("text");
    /** `key` is only for the list here: a new choice gets its id from the server */
    let choices = $state<{ key: number; id: string; label: string; price: string }[]>([]);
    let nextKey = 0;
    // Remounts the form each time it opens
    let opened = $state(0);

    const blankChoice = () => ({ key: nextKey++, id: "", label: "", price: "" });

    async function open(question: Question | null) {
        editing = question;
        type = question?.type ?? "text";
        choices = question?.choices.length
            ? question.choices.map((choice) => ({ key: nextKey++, id: choice.id, label: choice.label, price: choice.priceInput }))
            : [blankChoice(), blankChoice()];
        opened++;
        await tick();
        dialog.showModal();
    }

    async function addChoice() {
        const added = blankChoice();
        choices.push(added);
        await tick();
        document.getElementById(`q-choice-${added.key}`)?.focus();
    }

    async function remove(question: Question) {
        const ok = await confirm({
            title: `Remove “${question.label}”?`,
            description: sent
                ? "It won't be asked any more. Answers already sent are kept."
                : "Any answers in drafts are lost. It can't be undone.",
            confirmLabel: "Remove",
            confirmVariant: "danger",
        });
        if (!ok) return;
        router.delete(destroy({ comp: competition.id, question: question.id }).url, { preserveScroll: true, onSuccess: () => dialog.close() });
    }

    let moving = $state(false);

    function move(index: number, by: -1 | 1) {
        const ids = questions.map((question) => question.id);
        const button = document.activeElement as HTMLElement | null;
        [ids[index], ids[index + by]] = [ids[index + by], ids[index]];
        router.post(
            reorder(competition.id).url,
            { questions: ids },
            {
                preserveScroll: true,
                onStart: () => (moving = true),
                onFinish: async () => {
                    moving = false;
                    await tick();
                    button?.focus(); // it was disabled while saving
                },
            },
        );
    }

    const select = "v2-input w-full";
</script>

<svelte:head>
    <title>Questions - {competition.name} - Scoring.Events</title>
</svelte:head>

<PageHeading back={{ href: entry_form(competition.id).url, label: "Entry form" }} title="Questions" lead="What you ask beyond names, leagues and seed times.">
    {#snippet actions()}
        <button type="button" class="v2-btn v2-btn-primary" disabled={questions.length >= most} onclick={() => open(null)}>Add question</button>
    {/snippet}
</PageHeading>

<div class="max-w-3xl">
    <Alert tone="info" title="Only ask for what you need">
        Don't ask for dates of birth, addresses or phone numbers. Food and medical answers are sensitive, so only ask if you'll use them.
    </Alert>

    {#if questions.length > 0}
        <ol class="mt-6 border-t border-v2-border">
            {#each questions as question, i (question.id)}
                <li class="flex items-center gap-3 border-b border-v2-border py-3">
                    <span class="min-w-0 flex-1">
                        <button type="button" class="cursor-pointer text-left font-bold wrap-anywhere hover:text-v2-teal-text" onclick={() => open(question)}>
                            {question.label}<span class="sr-only">, edit</span>
                        </button>
                        <span class="block text-sm text-v2-muted">{about(question)}</span>
                        {#if question.choices.length > 0}
                            <span class="block text-sm wrap-anywhere text-v2-muted">
                                {question.choices.map((choice) => (choice.price ? `${choice.label} (+${money(choice.price)})` : choice.label)).join(", ")}
                            </span>
                        {/if}
                        {#if !isAsked(question.scope)}<span class="block text-sm text-v2-warning-text">Not asked, as this form has no {question.scope}s.</span>{/if}
                    </span>
                    <button type="button" class="v2-btn v2-btn-sm v2-btn-ghost" disabled={i === 0 || moving} onclick={() => move(i, -1)}>
                        <ArrowUp size={16} aria-hidden="true" /><span class="sr-only">Move {question.label} up</span>
                    </button>
                    <button type="button" class="v2-btn v2-btn-sm v2-btn-ghost" disabled={i === questions.length - 1 || moving} onclick={() => move(i, 1)}>
                        <ArrowDown size={16} aria-hidden="true" /><span class="sr-only">Move {question.label} down</span>
                    </button>
                </li>
            {/each}
        </ol>
    {:else}
        <EmptyState class="mt-6">No questions yet. Add one to ask about food, social numbers or shirts.</EmptyState>
    {/if}
</div>

<dialog bind:this={dialog} class="v2-modal" aria-labelledby="q-title" onclick={closeOnBackdrop}>
    <h2 id="q-title">{editing ? "Edit question" : "Add question"}</h2>

    {#key opened}
        <Form
            action={editing ? update({ comp: competition.id, question: editing.id }) : store(competition.id)}
            options={{ preserveScroll: true }}
            onSuccess={() => dialog.close()}
        >
            {#snippet children({ errors, processing })}
                <div class="mt-5">
                    <Field id="q-label" name="label" label="Question" value={editing?.label ?? ""} required maxlength={200} autocomplete="off" placeholder="T-shirt size" error={errors.label} />
                </div>
                <div class="v2-field">
                    <label for="q-type">Answer</label>
                    <select id="q-type" name="type" class={select} bind:value={type} aria-describedby={sent && editing ? "q-fixed" : undefined}>
                        {#each Object.entries(TYPE_LABEL) as [id, label] (id)}
                            <option value={id} disabled={sent && editing !== null && id !== editing.type}>{label}</option>
                        {/each}
                    </select>
                    {#if errors.type}<span class="v2-error">{errors.type}</span>{/if}
                </div>
                <div class="v2-field">
                    <label for="q-scope">Asked</label>
                    <select id="q-scope" name="scope" class={select} value={editing?.scope ?? "entry"} aria-describedby={sent && editing ? "q-fixed" : undefined}>
                        {#each SCOPES.filter((scope) => isAsked(scope.id) || scope.id === editing?.scope) as scope (scope.id)}
                            <option value={scope.id} disabled={sent && editing !== null && scope.id !== editing.scope}>{scope.label}</option>
                        {/each}
                    </select>
                    {#if sent && editing}<span id="q-fixed" class="v2-hint">Entries have been sent, so the kind of answer and who it's about can't change.</span>{/if}
                    {#if errors.scope}<span class="v2-error">{errors.scope}</span>{/if}
                </div>

                {#if type === "choice"}
                    <fieldset class="mt-5">
                        <legend class="mb-2 text-sm font-semibold">Choices</legend>
                        <div class="flex flex-col gap-3">
                            {#each choices as choice, i (choice.key)}
                                {@const error = errors[`choices.${i}.label`] ?? errors[`choices.${i}.price`]}
                                <div>
                                    <div class="flex items-center gap-2">
                                        <input type="hidden" name="choices[{i}][id]" value={choice.id} />
                                        <input id="q-choice-{choice.key}" name="choices[{i}][label]" class={["v2-input min-w-0 flex-1", errors[`choices.${i}.label`] && "is-invalid"]} bind:value={choice.label} maxlength="200" autocomplete="off" aria-label="Choice {i + 1}" aria-describedby={error ? `q-choice-${choice.key}-error` : undefined} />
                                        <input name="choices[{i}][price]" class={["v2-input w-24", errors[`choices.${i}.price`] && "is-invalid"]} bind:value={choice.price} inputmode="decimal" autocomplete="off" placeholder="£ extra" aria-label="Price of choice {i + 1}, in pounds" />
                                        <button type="button" class="v2-btn v2-btn-sm v2-btn-ghost" disabled={choices.length === 1} onclick={() => choices.splice(i, 1)}>
                                            Remove<span class="sr-only"> choice {i + 1}</span>
                                        </button>
                                    </div>
                                    {#if error}<span id="q-choice-{choice.key}-error" class="v2-error">{error}</span>{/if}
                                </div>
                            {/each}
                        </div>
                        {#if errors.choices}<span class="v2-error">{errors.choices}</span>{/if}
                        <button type="button" class="v2-btn v2-btn-sm mt-3" onclick={addChoice}>Add choice</button>
                    </fieldset>
                {/if}

                {#if type === "number" || type === "quantity"}
                    <div class="mt-4 grid gap-4 *:mt-0 sm:grid-cols-2">
                        <Field id="q-min" name="min" type="number" label="Minimum (optional)" value={String(editing?.min ?? "")} error={errors.min} hint={type === "quantity" ? "For anyone who wants some." : undefined} />
                        <Field id="q-max" name="max" type="number" label="Maximum (optional)" value={String(editing?.max ?? "")} error={errors.max} />
                    </div>
                {/if}

                {#if type === "tick" || type === "quantity"}
                    <div class="mt-4">
                        <Field id="q-price" name="unit_price" label={type === "tick" ? "Price if ticked (optional)" : "Price for each (optional)"} value={editing?.unitPriceInput ?? ""} inputmode="decimal" placeholder="0.00" autocomplete="off" hint="In pounds." error={errors.unit_price} />
                    </div>
                {/if}

                <div class="mt-4">
                    <Field id="q-help" name="help" label="Help (optional)" value={editing?.help ?? ""} maxlength={500} autocomplete="off" hint="Shown under the question." error={errors.help} />
                </div>
                <div class="mt-5">
                    <Switch name="required" label="Required" checked={editing?.required ?? false} hint={type === "tick" ? "They have to tick it to send their entry." : undefined} />
                </div>

                <div class="v2-modal-actions mt-6">
                    {#if editing}
                        <button type="button" class="v2-btn v2-btn-ghost mr-auto text-v2-danger-text" onclick={() => editing && remove(editing)}>Remove</button>
                    {/if}
                    <button type="button" class="v2-btn" onclick={() => dialog.close()}>Cancel</button>
                    <button type="submit" class="v2-btn v2-btn-primary" disabled={processing}>{editing ? "Save" : "Add question"}</button>
                </div>
            {/snippet}
        </Form>
    {/key}
</dialog>
