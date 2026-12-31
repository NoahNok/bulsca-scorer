<!--
    What an Online entry comes to: a line for each thing with a price, and the total.
-->
<script lang="ts">
    import { money } from "@/lib/money";
    import type { PriceLine } from "@/manage/types";
    import { totalOf } from "./questions";

    let { lines }: { lines: PriceLine[] } = $props();
</script>

<table class="w-full text-left text-[0.9375rem]">
    <thead class="sr-only"><tr><th scope="col">Item</th><th scope="col">Amount</th></tr></thead>
    <tbody>
        {#each lines as line (line.key)}
            <tr class="*:border-t *:border-v2-border *:py-2 *:align-top">
                <td class="pr-4 wrap-anywhere">
                    {line.label}
                    {#if line.quantity > 1}<span class="text-v2-muted">{line.quantity} × {money(line.unit)}</span>{/if}
                </td>
                <td class="w-px whitespace-nowrap text-right tabular-nums">{money(line.amount)}</td>
            </tr>
        {/each}
    </tbody>
    <tfoot>
        <tr class="font-extrabold *:border-t-2 *:border-v2-border *:py-2.5">
            <th scope="row" class="pr-4">Total</th>
            <td class="w-px whitespace-nowrap text-right tabular-nums">{money(totalOf(lines))}</td>
        </tr>
    </tfoot>
</table>
