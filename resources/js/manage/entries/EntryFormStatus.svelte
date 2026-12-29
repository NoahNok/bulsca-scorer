<!--
    Whether a competition's Entry form is taking entries, as a badge: Off, Opens later, Open or Closed.
-->
<script lang="ts">
    import type { EntryFormState } from "@/manage/types";

    let { status }: { status: EntryFormState } = $props();

    const LABELS: Record<EntryFormState, string> = { off: "Off", scheduled: "Opens later", open: "Open", closed: "Closed" };
</script>

<span class={["v2-badge whitespace-nowrap", status === "open" && "is-success"]}>{LABELS[status]}</span>
