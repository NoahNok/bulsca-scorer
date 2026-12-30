<!--
    What's in an Online entry, to read: its clubs, teams and competitors, one inside another, each with its
    leagues, seed times and answers.
-->
<script lang="ts">
    import type { EntryFormShape, EntryItem } from "@/manage/types";
    import Self from "./EntryItemList.svelte";
    import { eventsFor, KIND_LABEL } from "./items";
    import { answerText, questionsFor } from "./questions";

    let { items, form, inside = false }: { items: EntryItem[]; form: EntryFormShape; inside?: boolean } = $props();

    function details(item: EntryItem) {
        const leagues = form.leagues.filter((league) => item.leagues.includes(league.id)).map((league) => league.name);
        const seeds = eventsFor(form, item)
            .filter((event) => item.seeds[event.id])
            .map((event) => `${event.name} ${item.seeds[event.id]}`);
        const answers = questionsFor(form.questions, item.kind)
            .map((question) => [question.label, answerText(question, item.answers?.[question.id])])
            .filter(([, answer]) => answer)
            .map(([label, answer]) => `${label}: ${answer}`);
        return [...leagues, ...seeds, ...answers].join(" · ");
    }
</script>

<ul class={inside ? "mt-2 ml-4 border-l border-v2-border pl-4" : "border-t border-v2-border"}>
    {#each items as item (item.id)}
        <li class={inside ? "py-1" : "border-b border-v2-border py-3"}>
            <span class={["wrap-anywhere", item.kind === "competitor" ? "font-semibold" : "font-bold"]}>{item.name || "No name yet"}</span>
            <span class="ml-1 text-[0.8125rem] text-v2-muted">{KIND_LABEL[item.kind]}</span>
            {#if details(item)}<span class="block text-sm wrap-anywhere text-v2-muted">{details(item)}</span>{/if}
            {#if item.children.length > 0}<Self items={item.children} {form} inside />{/if}
        </li>
    {/each}
</ul>
