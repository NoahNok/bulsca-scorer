<script lang="ts">
    import { confirm } from "@/lib/confirm";
    import type { Drafts } from "@/lib/drafts.svelte";
    import { cn } from "@/utils/utils";
    import { History } from "@lucide/svelte";

    let {
        drafts,
        what,
        class: className = "",
    }: {
        drafts: Drafts;
        // what the page enters, as a lower case plural: "marks", "times", "places"
        what: string;
        class?: string;
    } = $props();

    async function discard() {
        const ok = await confirm({
            title: `Discard unsent ${what}?`,
            description: `This removes the ${what} you hadn't submitted from this phone.`,
            confirmLabel: "Discard",
            confirmVariant: "danger",
        });

        if (ok) drafts.discard();
    }
</script>

{#if drafts.restored || drafts.overtaken}
    <div
        role="status"
        class={cn(
            "flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800",
            className,
        )}
    >
        <History size={16} class="mt-0.5 shrink-0" />
        <div class="flex flex-col items-start gap-1">
            {#if drafts.restored}
                <p>Restored your unsent {what}. They still need submitting.</p>
            {/if}
            {#if drafts.overtaken}
                <p>
                    Some {what} were changed by someone else since you entered
                    yours, so those show what's saved now.
                </p>
            {/if}
            {#if drafts.restored}
                <button
                    type="button"
                    class="cursor-pointer font-semibold underline"
                    onclick={discard}
                >
                    Discard
                </button>
            {:else}
                <button
                    type="button"
                    class="cursor-pointer font-semibold underline"
                    onclick={() => drafts.dismiss()}
                >
                    OK
                </button>
            {/if}
        </div>
    </div>
{/if}
