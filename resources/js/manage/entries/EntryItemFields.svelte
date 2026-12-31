<!--
    One club, team or competitor of an Online entry being filled in, with what's inside it: its name, its
    leagues and seed times when the Entry form asks, and its Questions. Clubs and teams are headed blocks, competitors are rows.
    Edits `item` in place. Each input's id is `<item id>-<field>`, which is how the page finds one to focus.
-->
<script lang="ts">
    import Field from "@/manage/components/Field.svelte";
    import MultiSelect from "@/manage/components/MultiSelect.svelte";
    import { timeMask } from "@/manage/masks";
    import type { EntryFormShape, EntryItem } from "@/manage/types";
    import Self from "./EntryItemFields.svelte";
    import QuestionFields from "./QuestionFields.svelte";
    import { questionsFor } from "./questions";
    import { childKind, eventsFor, focusName, KIND_LABEL, newItem, takesLeagues } from "./items";

    let {
        item,
        form,
        errors,
        onremove,
        onnext,
        number,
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
    } = $props();

    const label = $derived(KIND_LABEL[item.kind]);
    const child = $derived(childKind(form, item));
    const leagueOptions = $derived(form.leagues.map((league) => ({ value: String(league.id), label: league.name })));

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
    <div class="grid gap-4 *:mt-0 sm:grid-cols-2">
        <Field
            id="{item.id}-name"
            label="{label} name"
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

<div
    class={item.kind === "team" ? "rounded-xl border border-v2-border bg-v2-card p-4" : item.kind === "competitor" ? "border-t border-v2-border py-4 first:border-t-0" : ""}
    role="group"
    aria-label="{label} {number}{item.name ? `: ${item.name}` : ''}"
>
    {#if onremove}
        <div class="mb-2 flex items-center justify-between gap-4">
            <span class="text-sm font-semibold text-v2-muted">{label} {number}</span>
            <button type="button" class="v2-btn v2-btn-sm v2-btn-ghost" onclick={onremove}>
                Remove<span class="sr-only"> {label.toLowerCase()} {item.name || number}</span>
            </button>
        </div>
    {/if}

    {@render fields()}

    {#if child}
        <div class={["mt-5 flex flex-col", child === "team" && "gap-4"]}>
            {#each item.children as inside, i (inside.id)}
                <Self item={inside} {form} {errors} number={i + 1} onremove={() => item.children.splice(i, 1)} onnext={() => goTo(child, i + 1)} />
            {/each}
        </div>
        {#if errors[`${item.id}.children`]}<p class="v2-error mt-2" role="alert">{errors[`${item.id}.children`]}</p>{/if}
        <button type="button" id="{item.id}-children" class="v2-btn v2-btn-sm mt-3" onclick={() => add(child)}>Add {KIND_LABEL[child].toLowerCase()}</button>
    {/if}
</div>
