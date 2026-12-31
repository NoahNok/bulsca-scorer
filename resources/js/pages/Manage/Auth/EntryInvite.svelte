<!--
    An invite to help with someone's Online entry (manage.my_entries.invites.show), from the link in its email,
    signed in to the account it's for. Doesn't say what's in the entry until they accept.
-->
<script lang="ts">
    import Alert from "@/manage/components/Alert.svelte";
    import DeclineInviteDialog from "@/manage/components/DeclineInviteDialog.svelte";
    import SubmitButton from "@/manage/components/SubmitButton.svelte";
    import { accept, decline } from "@/routes/manage/my_entries/invites";
    import { Form, Link } from "@inertiajs/svelte";

    let {
        invite,
        token,
        competition,
        own,
    }: {
        /** from is null once their account is gone */
        invite: { id: string; from: string | null };
        /** The emailed link's secret, sent back to answer it */
        token: string;
        competition: string;
        /** The entry they're already on for the same competition, which means they can't join this one */
        own: { url: string; draft: boolean; helping: boolean } | null;
    } = $props();

    const from = $derived(invite.from ?? "Someone");
    const options = $derived({ query: { token } });

    let declineDialog = $state<DeclineInviteDialog>();
</script>

<svelte:head>
    <title>Help with an entry - Scoring.Events</title>
</svelte:head>

<h1 class="a-title">Help with an entry</h1>
<p class="a-lead">
    {from} has asked you to help with their entry for <strong>{competition}</strong>. You'll be able to see it, change it, send it and withdraw it.
</p>

{#if own}
    <Alert tone="warning" title="You're already on an entry">
        You can only be on one entry for each competition.
        {own.helping ? "To help with this one, leave the other first." : own.draft ? "To help with this one, delete your draft first." : "You've sent yours, so ask them to invite someone else."}
        <Link href={own.url} class="v2-link-inline">Go to that entry</Link>
    </Alert>
{:else}
    <Form action={accept(invite.id, options)} class="a-form">
        {#snippet children({ errors, processing })}
            {#if errors.invite}<Alert tone="danger">{errors.invite}</Alert>{/if}
            <SubmitButton {processing}>Accept invite</SubmitButton>
        {/snippet}
    </Form>
{/if}

<p class="a-aside">
    Not for you? <button type="button" class="v2-link cursor-pointer" onclick={() => declineDialog?.open()}>Decline invite</button>
</p>

<DeclineInviteDialog bind:this={declineDialog} action={decline(invite.id, options)} {from} />
