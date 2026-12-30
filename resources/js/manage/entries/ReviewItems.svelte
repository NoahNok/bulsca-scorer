<!--
    What's in an Online entry, for an Organiser reviewing it: its clubs, teams and competitors, one inside
    another, with what's been added, changed or taken out since it was last accepted.
-->
<script lang="ts">
    import type { ReviewItem } from "@/manage/types";
    import { KIND_LABEL } from "./items";
    import Self from "./ReviewItems.svelte";

    let { items, inside = false }: { items: ReviewItem[]; inside?: boolean } = $props();

    const STATES = {
        added: { label: "Added", tone: "is-success" },
        changed: { label: "Changed", tone: "is-provisional" },
        removed: { label: "Taken out", tone: "is-danger" },
    };
</script>

<ul class={inside ? "mt-2 ml-4 border-l border-v2-border pl-4" : "border-t border-v2-border"}>
    {#each items as item (item.id)}
        <li class={inside ? "py-1.5" : "border-b border-v2-border py-3"}>
            <span class="flex flex-wrap items-baseline gap-x-2 gap-y-1">
                <span class={["wrap-anywhere", item.kind === "competitor" ? "font-semibold" : "font-bold", item.state === "removed" && "line-through"]}>{item.name}</span>
                <span class="text-[0.8125rem] text-v2-muted">{KIND_LABEL[item.kind]}</span>
                {#if item.state}<span class="v2-badge {STATES[item.state].tone}">{STATES[item.state].label}</span>{/if}
            </span>
            {#if item.leagues || item.seeds.length > 0}
                <span class="block text-sm text-v2-muted">
                    {[item.leagues, ...item.seeds.map(({ event, seed }) => `${event} ${seed}`)].filter(Boolean).join(" · ")}
                </span>
            {/if}
            {#if item.answers.length > 0}
                <span class="block text-sm wrap-anywhere text-v2-muted">{item.answers.map(({ label, value }) => `${label}: ${value}`).join(" · ")}</span>
            {/if}
            {#each item.changes as change, i (i)}
                <span class="block text-sm wrap-anywhere">
                    <span class="font-semibold">{change.label}:</span>
                    <span class="sr-only">was</span> <s class="text-v2-muted">{change.from}</s>
                    <span aria-hidden="true">→</span><span class="sr-only">, now</span>
                    {change.to}
                </span>
            {/each}
            {#if item.children.length > 0}<Self items={item.children} inside />{/if}
        </li>
    {/each}
</ul>
