<!--
    Turning reminder emails about Online entries off, for one or for all of them, and back on. Opened from the
    signed link in each reminder, signed in or not.
-->
<script lang="ts">
    import SubmitButton from "@/manage/components/SubmitButton.svelte";
    import { Form } from "@inertiajs/svelte";

    let {
        competition,
        reminders,
        url,
    }: {
        competition: string;
        /** off is for this entry only */
        reminders: "on" | "off" | "all_off";
        /** This page's own, signed */
        url: string;
    } = $props();
</script>

<svelte:head>
    <title>Reminder emails - Scoring.Events</title>
</svelte:head>

{#snippet choice(value: typeof reminders, label: string, variant: "primary" | "plain" = "primary")}
    <Form action={url} method="post">
        {#snippet children({ processing })}
            <input type="hidden" name="reminders" {value} />
            {#if variant === "primary"}
                <SubmitButton {processing}>{label}</SubmitButton>
            {:else}
                <button type="submit" class="v2-btn h-11 w-full justify-center" disabled={processing}>{label}</button>
            {/if}
        {/snippet}
    </Form>
{/snippet}

<h1 class="a-title">Reminder emails</h1>
<p class="a-lead" role="status">
    {#if reminders === "on"}
        We'll remind you if you haven't sent your entry for <strong>{competition}</strong>, or need to change it.
    {:else if reminders === "off"}
        Reminders are off for your <strong>{competition}</strong> entry.
    {:else}
        Reminders are off for all of your entries.
    {/if}
</p>

<div class="a-form">
    {#if reminders === "on"}
        {@render choice("off", "Turn off for this entry")}
        {@render choice("all_off", "Turn off for all my entries", "plain")}
    {:else}
        {#if reminders === "off"}{@render choice("all_off", "Turn off for all my entries")}{/if}
        {@render choice("on", "Turn back on", "plain")}
    {/if}
</div>

<p class="a-aside">We'll still email you when an entry is received, accepted, sent back, opened for changes or declined.</p>
