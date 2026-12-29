<script lang="ts">
    import {
        markOOF,
        markTime,
    } from "@/actions/App/Http/Controllers/DigitalJudge/Event/EventJudgeController";
    import SectionLabel from "@/components/SectionLabel.svelte";
    import { heatLabel, heatQuery } from "@/lib/heats";
    import type { Competition, SpeedEvent } from "@/types/base";
    import type { ConfirmHeat } from "@/types/results";
    import { Link } from "@inertiajs/svelte";
    import { TriangleAlert } from "@lucide/svelte";
    import ViolationList from "./ViolationList.svelte";

    let {
        competition,
        event,
        heat,
        isRopeThrow = false,
    }: {
        competition: Competition;
        event: SpeedEvent;
        heat: ConfirmHeat;
        isRopeThrow?: boolean;
    } = $props();

    let hasConflict = $derived(heat.lanes.some((lane) => lane.entity !== null && lane.conflict));
    let heatParams = $derived({ competition, event, heat: heat.heat });
</script>

<div>
    <div class="mb-2 flex items-end justify-between">
        <SectionLabel>{heatLabel(heat)}</SectionLabel>
        <span class="text-xs text-gray-400">
            OOF · {isRopeThrow ? "Result" : "Time"}
        </span>
    </div>

    {#if hasConflict}
        <div
            class="mb-2 flex items-start gap-3 rounded-xl border border-amber-200 bg-amber-50 p-3 text-sm text-amber-800"
        >
            <TriangleAlert size={16} class="mt-0.5 shrink-0" />
            <div class="flex flex-col gap-1">
                <p>The times and order of finish disagree in the highlighted lanes.</p>
                <p class="flex flex-wrap gap-x-4 gap-y-1">
                    <Link href={markTime(heatParams, heatQuery(heat))} class="font-semibold underline">
                        Change times
                    </Link>
                    <Link href={markOOF(heatParams, heatQuery(heat))} class="font-semibold underline">
                        Change order of finish
                    </Link>
                </p>
            </div>
        </div>
    {/if}

    <ol class="divide-y overflow-hidden rounded-xl border bg-white shadow-sm">
        {#each heat.lanes as lane (lane.lane)}
            <li
                class="flex flex-col gap-2 px-3 py-2 {lane.entity === null
                    ? 'opacity-60'
                    : lane.conflict
                      ? 'bg-amber-50'
                      : ''}"
            >
                <div class="flex items-center gap-3">
                    <span
                        class="flex size-7 shrink-0 items-center justify-center rounded-md bg-gray-100 text-xs font-semibold text-gray-600"
                        title="Lane {lane.lane}"
                    >
                        {lane.lane}
                    </span>

                    {#if lane.entity === null}
                        <span class="flex-1 text-sm text-gray-400 italic">Empty lane</span>
                    {:else}
                        <span class="min-w-0 flex-1 truncate text-sm font-medium text-gray-900">
                            {lane.entity.name}
                        </span>

                        <span
                            class="flex size-7 shrink-0 items-center justify-center rounded-md text-xs font-semibold {lane.oof
                                ? 'bg-se/20 text-teal-700'
                                : 'bg-amber-100 text-amber-700'}"
                            title={lane.oof ? `Finished ${lane.oof}` : "No order of finish"}
                        >
                            {lane.oof ?? "–"}
                        </span>

                        <span
                            class="w-20 shrink-0 text-right font-mono text-sm font-semibold {lane.resultIsDq
                                ? 'text-red-700'
                                : lane.result === null
                                  ? 'text-amber-700'
                                  : 'text-gray-900'}"
                            title={lane.result === null ? "No result entered" : undefined}
                        >
                            {lane.result ?? "–"}
                        </span>
                    {/if}
                </div>

                {#if lane.entity !== null}
                    <ViolationList violations={lane} class="pl-10" />
                {/if}
            </li>
        {/each}
    </ol>
</div>
