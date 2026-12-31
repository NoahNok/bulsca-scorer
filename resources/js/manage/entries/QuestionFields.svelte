<!--
    The inputs for an Entry form's Questions about one thing: the entry, a team or a competitor. Edits `answers`
    in place, by Question id. Each input's id is `<id>-answers-<question>`, which is how the page finds one to focus.
-->
<script lang="ts">
    import Field from "@/manage/components/Field.svelte";
    import { money } from "@/lib/money";
    import type { Answers, EntryQuestion } from "@/manage/types";
    import { priceOf } from "./questions";

    let {
        id,
        questions,
        answers,
        errors,
    }: {
        /** The item's, or "entry" */
        id: string;
        questions: EntryQuestion[];
        answers: Answers;
        /** By "<id>.answers.<question>" */
        errors: Record<string, string>;
    } = $props();

    const INPUT = {
        text: { type: "text", maxlength: 500 },
        number: { type: "text", inputmode: "decimal", maxlength: 30 },
        date: { type: "date" },
        quantity: { type: "text", inputmode: "numeric", maxlength: 5 },
    } as const;

    const labelOf = (question: EntryQuestion) => `${question.label}${question.required ? "" : " (optional)"}`;
    const hintOf = (question: EntryQuestion) => [priceOf(question), question.help].filter(Boolean).join(". ") || undefined;
</script>

{#each questions as question (question.id)}
    {@const inputId = `${id}-answers-${question.id}`}
    {@const error = errors[`${id}.answers.${question.id}`]}
    {@const hint = hintOf(question)}
    {@const describedBy = [error && `${inputId}-error`, hint && `${inputId}-hint`].filter(Boolean).join(" ") || undefined}
    {#if question.type === "tick"}
        <div class="self-center">
            <label class="v2-check items-start">
                <input
                    id={inputId}
                    type="checkbox"
                    class="mt-[0.2rem] shrink-0"
                    checked={answers[question.id] === true}
                    aria-invalid={error ? "true" : undefined}
                    aria-describedby={describedBy}
                    onchange={(event) => (answers[question.id] = event.currentTarget.checked)}
                />
                <span class="wrap-anywhere">
                    {question.label}
                    {#if hint}<span id="{inputId}-hint" class="v2-hint block">{hint}</span>{/if}
                </span>
            </label>
            {#if error}<span id="{inputId}-error" class="v2-error">{error}</span>{/if}
        </div>
    {:else if question.type === "choice"}
        <div class="v2-field">
            <label for={inputId}>{labelOf(question)}</label>
            <select
                id={inputId}
                class={["v2-input w-full", error && "is-invalid"]}
                value={answers[question.id] ?? ""}
                aria-invalid={error ? "true" : undefined}
                aria-describedby={describedBy}
                onchange={(event) => (answers[question.id] = event.currentTarget.value)}
            >
                <option value="">{question.required ? "Choose one" : "None"}</option>
                {#each question.choices as choice (choice.id)}
                    <option value={choice.id}>{choice.label}{choice.price ? ` (+${money(choice.price)})` : ""}</option>
                {/each}
            </select>
            {#if hint}<span id="{inputId}-hint" class="v2-hint">{hint}</span>{/if}
            {#if error}<span id="{inputId}-error" class="v2-error">{error}</span>{/if}
        </div>
    {:else}
        <Field
            id={inputId}
            label={labelOf(question)}
            value={String(answers[question.id] ?? "")}
            {...INPUT[question.type]}
            autocomplete="off"
            {hint}
            {error}
            oninput={(event) => (answers[question.id] = event.currentTarget.value)}
        />
    {/if}
{/each}
