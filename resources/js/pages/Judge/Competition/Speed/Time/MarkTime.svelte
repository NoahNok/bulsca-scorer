<script module lang="ts">
    export const layout = {
        title: "Times",
    };
</script>

<script lang="ts">
    import {
        markTime,
        selectTimeHeat,
        storeTime,
    } from "@/actions/App/Http/Controllers/DigitalJudge/Event/EventJudgeController";

    import { home } from "@/actions/App/Http/Controllers/DigitalJudge/JudgeController";

    import ActionStatusModal from "@/components/ActionStatusModal.svelte";

    import AppHead from "@/components/AppHead.svelte";
    import BackLink from "@/components/BackLink.svelte";
    import Button from "@/components/Button.svelte";
    import DraftNotice from "@/components/Judging/DraftNotice.svelte";
    import Lane from "@/components/Judging/Speed/Lane.svelte";
    import ResultKeyBar from "@/components/Judging/Speed/ResultKeyBar.svelte";
    import SignOffCheckbox from "@/components/Judging/SignOffCheckbox.svelte";
    import SectionLabel from "@/components/SectionLabel.svelte";
    import { draftKey, Drafts } from "@/lib/drafts.svelte";
    import { heatKey, heatLabel, heatQuery, laneCount } from "@/lib/heats";
    import { keepScreenAwake } from "@/lib/wakeLock.svelte";

    import type { Competition, Heat, SpeedEvent } from "@/types/base";
    import { Link, page, useHttp } from "@inertiajs/svelte";
    import { ArrowRight, Check, House, Info } from "@lucide/svelte";

    let {
        competition,
        event,
        heat,
        existingTimes = {},
    }: {
        competition: Competition;
        event: SpeedEvent;
        heat: Heat;
        existingTimes?: Record<number, any>;
    } = $props();

    let modalRef: ActionStatusModal | null = null;

    // keyed by entity id. PHP sends an empty array as [] rather than {}, and
    // setting times[entityId] on an array pads it with nulls when serialised.
    // Copied, not derived: Inertia replaces the props with a fresh copy just after the first load, which
    // would undo a restored draft. Each heat is a new visit, so the page remounts with its own times
    // svelte-ignore state_referenced_locally
    let times = $state<Record<number, any>>({ ...existingTimes });

    keepScreenAwake();

    const drafts = new Drafts(() => [
        {
            key: draftKey(page.props.auth.user.id, competition.id, "times", event.id, heatKey(heat)),
            // every lane, as existingTimes only has the ones with a time
            saved: Object.fromEntries(
                (heat.lanes ?? []).map((l) => [l.entity.id, existingTimes[l.entity.id] ?? null]),
            ),
            entered: () => times,
            fill: (fields) => {
                for (const [id, time] of Object.entries(fields)) times[Number(id)] = time ?? "";
            },
        },
    ]);

    let hasNextHeat = $state<boolean>(true);

    let laneList = $state<HTMLDivElement>();

    const http = useHttp<{}, { hasNextHeat: boolean }>().transform(() => ({
        mark: times,
    }));

    function submit(e: SubmitEvent) {
        e.preventDefault();
        send();
    }

    async function send() {
        let req = http.post(
            storeTime({
                competition: competition,
                event: event,
                heat: heat.heat,
            }, heatQuery(heat)).url,
            {
                onSuccess(response, httpResponse) {
                    hasNextHeat = response.hasNextHeat;
                },
            },
        );

        const success = await modalRef?.showFor(req);

        if (success) {
            drafts.finish();
            modalRef?.setTitleAndMessage(
                "Times Submitted",
                hasNextHeat
                    ? "Your times have been submitted successfully."
                    : "You've finished marking all times for this event.",
            );
        }
    }

</script>

<AppHead title="{heatLabel(heat)} - Times - {event.name} - {competition.name}" />


<section class="flex flex-col">
    <p class="font-archivo -mb-2">{competition.name}</p>
    <h2>{event.name}</h2>

    <BackLink
        href={selectTimeHeat({ competition, event })}
        label="Change heat"
        class="mt-2 mb-4"
    />

    <SectionLabel>Times</SectionLabel>
    <p class="font-archivo text-xl font-semibold">{heatLabel(heat)}</p>

    <div
        class="mt-3 flex items-start gap-3 rounded-xl bg-gray-50 p-3 text-sm text-gray-700"
    >
        <Info size={16} class="mt-0.5 shrink-0 text-gray-400" />
        <p>
            Enter times as <strong class="font-mono">00:00.00</strong>, including
            leading zeros. For <strong>DNF</strong>, <strong>DNS</strong> or
            <strong>OOT</strong>, tap the buttons above the keyboard.
            {#if event.name == "Rope Throw"}
                For Rope Throw you can instead enter how many people were pulled
                in (0–3).
            {/if}
        </p>
    </div>

    <DraftNotice {drafts} what="times" class="mt-3" />

    <form onsubmit={submit} class="mt-4 flex flex-col gap-4">
        <div
            bind:this={laneList}
            class="divide-y overflow-hidden rounded-xl border bg-white shadow-sm"
        >
            {#each Array.from({ length: laneCount(heat, event.max_lanes) }, (_, i) => i + 1) as lane}
                <Lane
                    lane={heat.lanes?.find((l) => l.lane === lane) ?? lane}
                    bind:times
                    allowSingleDigit={event.name === "Rope Throw"}
                />
            {/each}
        </div>

        <SignOffCheckbox id="check-conf" name="check_conf" class="mt-2" />

        <Button type="submit" label="Submit Times" class="w-full" icon={Check} />
    </form>

    <ResultKeyBar scope={laneList} />

    <ActionStatusModal
        bind:this={modalRef}
        title="Submitting Times"
        message="Submitting your times..."
        kept={drafts.stored ? "times" : undefined}
        onretry={send}
    >
        {#snippet success()}
            {#if hasNextHeat}
                <Link
                    href={markTime({
                        competition: competition,
                        event: event,
                        heat: heat.heat + 1,
                    }, heatQuery(heat))}
                    viewTransition
                    class="w-full"
                >
                    <Button
                        class="mb-0! w-full"
                        label="Next heat"
                        type="button"
                        icon={ArrowRight}
                    />
                </Link>
            {/if}

            <Link
                href={home({
                    competition: competition.id,
                })}
                class="w-full"
            >
                <Button
                    variant="secondary"
                    class="mb-0! w-full py-1.5"
                    label="Home"
                    type="button"
                    icon={House}
                />
            </Link>
        {/snippet}
    </ActionStatusModal>
</section>
