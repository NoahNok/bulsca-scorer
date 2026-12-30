<!--
    Whether an Online entry has been paid for, as a badge. It's worked out from its balance.
-->
<script lang="ts" module>
    import type { PaymentStatus } from "@/manage/types";

    export const PAYMENT_LABELS: Record<PaymentStatus, string> = {
        unpaid: "Unpaid",
        part_paid: "Part paid",
        paid: "Paid",
        overpaid: "Overpaid",
        nothing: "Nothing to pay",
    };
</script>

<script lang="ts">
    let { status }: { status: PaymentStatus } = $props();

    const TONES: Partial<Record<PaymentStatus, string>> = { part_paid: "is-provisional", paid: "is-success", overpaid: "is-danger" };
</script>

<span class={["v2-badge whitespace-nowrap", TONES[status]]}>{PAYMENT_LABELS[status]}</span>
