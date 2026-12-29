<!--
    Where an Online entry has got to, as a badge.
-->
<script lang="ts">
    import type { OnlineEntryStatus } from "@/manage/types";

    let { status }: { status: OnlineEntryStatus } = $props();

    const LABELS: Record<OnlineEntryStatus, string> = {
        draft: "Not sent",
        sent: "Sent",
        sent_back: "Needs changes",
        accepted: "Accepted",
        declined: "Declined",
        withdrawn: "Withdrawn",
    };
    const TONES: Partial<Record<OnlineEntryStatus, string>> = {
        draft: "is-provisional",
        sent_back: "is-provisional",
        accepted: "is-success",
        declined: "is-danger",
    };
</script>

<span class={["v2-badge whitespace-nowrap", TONES[status]]}>{LABELS[status]}</span>
