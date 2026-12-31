<!--
    One club, team or competitor of an Online entry being filled in, with what's inside it: its name, its
    leagues and seed times when the Entry form asks, and its Questions. Competitors are
    compact rows, on one line when there's only a name to give. A team with competitors folds away under its
    name and how many are in it, and starts folded in a long entry (`foldTeams`).
    Edits `item` in place. Each input's id is `<item id>-<field>`, which is how the page finds one to focus.
-->
<script lang="ts">
    import { plural } from "@/lib/plural";
    import Field from "@/manage/components/Field.svelte";
    import MultiSelect from "@/manage/components/MultiSelect.svelte";
    import { timeMask } from "@/manage/masks";
    import { ChevronDown, X } from "@lucide/svelte";
    import { untrack } from "svelte";
    import type { EntryFormShape, EntryItem } from "@/manage/types";
    import Self from "./EntryItemFields.svelte";
    import QuestionFields from "./QuestionFields.svelte";
    import { questionsFor } from "./questions";
    import { childKind, eventsFor, focusName, hasErrors, KIND_LABEL, newItem, takesLeagues } from "./items";

    let {
        item,
        form,
        errors,
        onremove,
        onnext,
        number,
        foldTeams = false,
    }: {
        item: EntryItem;
        form: EntryFormShape;
        /** By "<item id>.<field>" */
        errors: Record<string, string>;
        /** Left out when it can't be removed (the club) */
        onremove?: () => void;
        /** Goes to the one after it, adding it if need be. Left out when there isn't one to go to */
        onnext?: () => void;
        /** Its place in the list, for its label */
        number: number;
        foldTeams?: boolean;
    } = $props();

    const label = $derived(KIND_LABEL[item.kind]);
    const child = $derived(childKind(form, item));
    const leagueOptions = $derived(form.leagues.map((league) => ({ value: String(league.id), label: league.name })));

    // One line, when there's nothing but a name
    const nameOnly = $derived(
        item.kind === "competitor" && !takesLeagues(form, item) && eventsFor(form, item).length === 0 && questionsFor(form.questions, "competitor").length === 0,
    );

    // A team that's still being filled in stays open
    let open = $state(untrack(() => !(foldTeams && item.name.trim() !== "" && item.children.length > 0)));
    $effect(() => {
        if (hasErrors(item, errors)) open = true;
    });

    function add(kind: EntryItem["kind"]) {
        const added = newItem(kind);
        item.children.push(added);
        focusName(added);
    }

    /** The child at that place, or a new one after the last */
    function goTo(kind: EntryItem["kind"], place: number) {
        if (place < item.children.length) focusName(item.children[place]);
        else add(kind);
    }

    /** Enter in the name goes on to the next name: what's inside this first, then what's after it */
    function nextOnEnter(event: KeyboardEvent) {
        if (event.key !== "Enter" || event.isComposing) return;
        event.preventDefault();
        if (!item.name.trim()) return; // not a row of empty ones
        if (child) goTo(child, 0);
        else onnext?.();
    }

    const hints: Record<EntryItem["kind"], string | undefined> = {
        club: undefined,
        team: "Such as A or B. Your club's name goes with it.",
        competitor: undefined,
    };
</script>

{#snippet fields()}
    <div class={["grid *:mt-0", item.kind === "competitor" ? !nameOnly && "gap-3 sm:grid-cols-[repeat(auto-fit,minmax(11rem,1fr))]" : "gap-4 sm:grid-cols-2"]}>
        <Field
            id="{item.id}-name"
            label={nameOnly ? `Competitor ${number} name` : `${label} name`}
            hideLabel={nameOnly}
            value={item.name}
            maxlength={255}
            autocomplete="off"
            hint={form.levels[0] === "club" ? hints[item.kind] : undefined}
            error={errors[`${item.id}.name`]}
            enterkeyhint="next"
            oninput={(event) => (item.name = event.currentTarget.value)}
            onkeydown={nextOnEnter}
        />
        {#if takesLeagues(form, item)}
            <MultiSelect
                id="{item.id}-leagues"
                label="Leagues"
                name="leagues[]"
                options={leagueOptions}
                placeholder="Choose a league"
                error={errors[`${item.id}.leagues`]}
                bind:value={() => item.leagues.map(String), (chosen) => (item.leagues = chosen.map(Number))}
            />
        {/if}
        {#each eventsFor(form, item) as event (event.id)}
            <Field
                id="{item.id}-seeds-{event.id}"
                label={event.name}
                value={item.seeds[event.id] ?? ""}
                mask={timeMask}
                inputmode="numeric"
                placeholder="01:23.45"
                autocomplete="off"
                error={errors[`${item.id}.seeds.${event.id}`]}
                oninput={(event_) => (item.seeds[event.id] = event_.currentTarget.value)}
            />
        {/each}
        {#if item.kind !== "club"}
            <QuestionFields id={item.id} questions={questionsFor(form.questions, item.kind)} answers={item.answers ?? {}} {errors} />
        {/if}
    </div>
{/snippet}

{#snippet inside(kind: EntryItem["kind"])}
    <div class={["flex flex-col", kind === "team" && "gap-4"]}>
        {#each item.children as inner, i (inner.id)}
            <Self item={inner} {form} {errors} {foldTeams} number={i + 1} onremove={() => item.children.splice(i, 1)} onnext={() => goTo(kind, i + 1)} />
        {/each}
    </div>
    {#if errors[`${item.id}.children`]}<p class="v2-error mt-2" role="alert">{errors[`${item.id}.children`]}</p>{/if}
{/snippet}

{#snippet addButton(kind: EntryItem["kind"])}
    <button type="button" id="{item.id}-children" class="v2-btn v2-btn-sm" onclick={() => add(kind)}>Add {KIND_LABEL[kind].toLowerCase()}</button>
{/snippet}

{#snippet removeButton()}
    <button type="button" class="v2-btn v2-btn-sm v2-btn-ghost" onclick={onremove}>
        Remove<span class="sr-only"> {label.toLowerCase()} {item.name || number}</span>
    </button>
{/snippet}

{#if item.kind === "competitor"}
    <div class="flex items-start gap-2 border-t border-v2-border py-2 first:border-t-0" role="group" aria-label="Competitor {number}{item.name ? `: ${item.name}` : ''}">
        <!-- level with the inputs, which are under labels when there's more than a name -->
        <span class={["w-6 shrink-0 text-right text-sm leading-11 text-v2-muted tabular-nums", !nameOnly && "mt-7"]} aria-hidden="true">{number}</span>
        <div class="min-w-0 flex-1">{@render fields()}</div>
        {#if onremove}
            <button
                type="button"
                class={["grid size-11 shrink-0 cursor-pointer place-items-center rounded-md text-v2-muted hover:bg-v2-danger-soft hover:text-v2-danger-text", !nameOnly && "mt-7"]}
                aria-label="Remove competitor {item.name || number}"
                title="Remove"
                onclick={onremove}><X size={18} aria-hidden="true" /></button
            >
        {/if}
    </div>
{:else if item.kind === "team" && child}
    <details class="group rounded-xl border border-v2-border bg-v2-card" aria-label="Team {number}{item.name ? `: ${item.name}` : ''}" bind:open>
        <summary class="flex cursor-pointer list-none items-center gap-3 p-4 [&::-webkit-details-marker]:hidden">
            <span class="min-w-0 font-bold wrap-anywhere">{item.name.trim() || `Team ${number}`}</span>
            <span class="ml-auto shrink-0 text-sm text-v2-muted">{plural(item.children.length, "competitor")}</span>
            <ChevronDown size={18} class="shrink-0 text-v2-muted transition-transform group-open:rotate-180 motion-reduce:transition-none" aria-hidden="true" />
        </summary>
        <div class="px-4 pb-4">
            {@render fields()}
            <div class="mt-4">{@render inside(child)}</div>
            <div class="mt-3 flex items-center justify-between gap-4">
                {@render addButton(child)}
                {#if onremove}{@render removeButton()}{/if}
            </div>
        </div>
    </details>
{:else}
    <div class={item.kind === "team" ? "rounded-xl border border-v2-border bg-v2-card p-4" : ""} role="group" aria-label="{label} {number}{item.name ? `: ${item.name}` : ''}">
        {#if onremove}
            <div class="mb-2 flex items-center justify-between gap-4">
                <span class="text-sm font-semibold text-v2-muted">{label} {number}</span>
                {@render removeButton()}
            </div>
        {/if}
        {@render fields()}
        {#if child}
            <div class="mt-5">{@render inside(child)}</div>
            <div class="mt-3">{@render addButton(child)}</div>
        {/if}
    </div>
{/if}
