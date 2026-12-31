<!--
    A part of a long form folded away under its heading, for settings most people leave alone. `state` says what
    they're set to, so nobody has to open it to check. It opens by itself when something in it is wrong: pass
    `invalid` for an error from the server. What's in it is sent whether it's open or not.
-->
<script lang="ts">
    import { ChevronDown } from "@lucide/svelte";
    import type { Snippet } from "svelte";

    let { title, state: summary, invalid = false, children }: { title: string; state: string; invalid?: boolean; children: Snippet } = $props();

    let details: HTMLDetailsElement;

    $effect(() => {
        if (invalid) details.open = true;
    });
</script>

<!-- The browser can't point at a field it's refusing while it's folded away -->
<details bind:this={details} class="group border-t border-v2-border" oninvalidcapture={() => (details.open = true)}>
    <summary class="flex cursor-pointer list-none items-center gap-3 py-4 [&::-webkit-details-marker]:hidden">
        <h3 class="text-lg font-extrabold uppercase">{title}</h3>
        <span class="ml-auto min-w-0 text-right text-sm wrap-anywhere text-v2-muted">{summary}</span>
        <ChevronDown size={18} class="shrink-0 text-v2-muted transition-transform group-open:rotate-180 motion-reduce:transition-none" aria-hidden="true" />
    </summary>
    <div class="pb-6">{@render children()}</div>
</details>
