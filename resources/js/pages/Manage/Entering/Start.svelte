<!--
    Starting an Online entry (manage.my_entries.start), from the public page's Enter button: asks for the
    Entry code if the competition has one, and offers their past entries to copy. Someone who's already started never sees this.
-->
<script lang="ts">
    import { store } from "@/actions/App/Http/Controllers/Manage/MyEntriesController";
    import { shortDate } from "@/lib/dates";
    import Alert from "@/manage/components/Alert.svelte";
    import Field from "@/manage/components/Field.svelte";
    import SubmitButton from "@/manage/components/SubmitButton.svelte";
    import type { EntryFormState } from "@/manage/types";
    import { Form } from "@inertiajs/svelte";

    let {
        competition,
        needsCode,
        past,
        status,
    }: {
        competition: { id: number; name: string; when: string; where: string; url: string };
        needsCode: boolean;
        /** Their own entries they can copy, latest first */
        past: { id: string; competition: string; when: string; title: string }[];
        status: EntryFormState;
    } = $props();
</script>

<svelte:head>
    <title>Enter {competition.name} - Scoring.Events</title>
</svelte:head>

<div class="mx-auto max-w-lg">
    <a href={competition.url} class="v2-link-muted text-sm">← About entering</a>
    <h1 class="mt-4 text-[1.75rem] leading-[1.1] font-extrabold wrap-anywhere uppercase">Enter {competition.name}</h1>
    <p class="mt-2 leading-[1.6] text-v2-muted">{shortDate(competition.when)} · {competition.where}</p>

    <div class="mt-7">
        {#if status !== "open"}
            <Alert tone="info">{status === "closed" ? "Entries have closed." : "Entries haven't opened yet."}</Alert>
        {:else}
            <Form action={store(competition.id)} class="flex flex-col gap-5">
                {#snippet children({ errors, processing })}
                    {#if needsCode}
                        <Field
                            id="code"
                            name="code"
                            label="Entry code"
                            required
                            maxlength={30}
                            autocomplete="off"
                            autocapitalize="characters"
                            spellcheck={false}
                            style="text-transform: uppercase"
                            hint="The Organiser gives you this."
                            error={errors.code}
                        />
                    {:else if errors.code}
                        <Alert tone="danger">{errors.code}</Alert>
                    {/if}
                    {#if past.length > 0}
                        <div class="v2-field">
                            <label for="copy">Copy a past entry</label>
                            <select id="copy" name="copy" class={["v2-input w-full", (errors.copy || errors.items) && "is-invalid"]} aria-describedby="copy-hint">
                                <option value="">No, start a new one</option>
                                {#each past as entry (entry.id)}
                                    <option value={entry.id}>{entry.competition}, {shortDate(entry.when)}: {entry.title}</option>
                                {/each}
                            </select>
                            <span id="copy-hint" class="v2-hint">It fills in what this form asks for. You can change it before you send it.</span>
                            {#if errors.copy || errors.items}<span class="v2-error">{errors.copy ?? errors.items}</span>{/if}
                        </div>
                    {/if}
                    <SubmitButton {processing}>Start entry</SubmitButton>
                    <p class="text-sm text-v2-muted">It saves as you go, so you can finish it later. The Organiser sees it once you send it, with your name and email.</p>
                {/snippet}
            </Form>
        {/if}
    </div>
</div>
