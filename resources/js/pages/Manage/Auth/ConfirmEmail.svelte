<!--
    The last step of signing up, or of signing in to an account whose email was never confirmed: the 6-digit
    PIN we emailed. It's sent as soon as all 6 digits are in.
-->
<script lang="ts">
    import { resend, store } from "@/actions/App/Http/Controllers/Auth/ConfirmEmailController";
    import Field from "@/manage/components/Field.svelte";
    import SubmitButton from "@/manage/components/SubmitButton.svelte";
    import { register } from "@/routes";
    import { Form, Link, router } from "@inertiajs/svelte";

    let { email }: { email: string } = $props();

    let resending = $state(false);

    function sendAgain() {
        router.post(resend(), {}, { onStart: () => (resending = true), onFinish: () => (resending = false) });
    }
</script>

<svelte:head>
    <title>Confirm your email - Scoring.Events</title>
</svelte:head>

<h1 class="a-title">Confirm your email</h1>
<p class="a-lead">
    Enter the 6-digit PIN we sent to <strong class="text-v2-ink wrap-anywhere">{email}</strong>. It works for 2 minutes.
</p>

<Form action={store()} resetOnError class="a-form">
    {#snippet children({ errors, processing, submit })}
        <Field
            id="pin"
            name="pin"
            label="PIN"
            inputmode="numeric"
            autocomplete="one-time-code"
            pattern={"\\d{6}"}
            maxlength={6}
            required
            error={errors.pin}
            oninput={(event) => {
                const input = event.currentTarget;
                input.value = input.value.replace(/\D/g, "");
                if (input.value.length === 6 && !processing) submit();
            }}
        />
        <SubmitButton {processing}>Confirm</SubmitButton>
    {/snippet}
</Form>

<p class="a-aside">
    Didn't get it?
    <button type="button" class="v2-link cursor-pointer disabled:cursor-progress" disabled={resending} onclick={sendAgain}>
        Send a new PIN
    </button>
</p>
<p class="mt-3 text-sm text-v2-muted">
    Wrong email? <Link href={register()} class="v2-link">Start again</Link>
</p>
