<!--
    Sign up for a Basic account: entering competitions and the Digital Judge. A PIN sent to their email
    (ConfirmEmail) finishes it. Organisers get a Full account from an Invite instead.
-->
<script lang="ts">
    import { store } from "@/actions/App/Http/Controllers/Auth/RegisteredUserController";
    import Field from "@/manage/components/Field.svelte";
    import LegalNotice from "@/manage/components/LegalNotice.svelte";
    import SubmitButton from "@/manage/components/SubmitButton.svelte";
    import { login } from "@/routes";
    import { Form, Link, page } from "@inertiajs/svelte";
</script>

<svelte:head>
    <title>Create an account - Scoring.Events</title>
</svelte:head>

<h1 class="a-title">Create an account</h1>
<p class="a-lead">Enter competitions, and officiate at them in the Digital Judge.</p>

<Form action={store()} resetOnError={["password", "password_confirmation"]} class="a-form">
    {#snippet children({ errors, processing })}
        <Field id="name" name="name" label="Name" autocomplete="name" required maxlength={255} error={errors.name} />
        <Field
            id="email"
            name="email"
            type="email"
            label="Email"
            autocomplete="username"
            required
            maxlength={255}
            hint="We'll send a PIN here to check it's yours."
            error={errors.email}
        />
        <Field
            id="password"
            name="password"
            type="password"
            label="Password"
            autocomplete="new-password"
            required
            minlength={8}
            hint="At least 8 characters."
            error={errors.password}
        />
        <Field
            id="password_confirmation"
            name="password_confirmation"
            type="password"
            label="Confirm password"
            autocomplete="new-password"
            required
        />

        <SubmitButton {processing}>Create account</SubmitButton>
        <LegalNotice />
    {/snippet}
</Form>

<p class="a-aside">
    Already have an account? <Link href={login()} class="v2-link">Sign in</Link>
</p>
<p class="mt-3 text-sm text-v2-muted">
    Running a competition? Organisers are added by invite. Email
    <a href="mailto:{page.props.legal.contactEmail}" class="v2-link-inline">{page.props.legal.contactEmail}</a> to get
    started.
</p>
