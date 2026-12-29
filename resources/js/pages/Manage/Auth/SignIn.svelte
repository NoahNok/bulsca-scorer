<!--
    Sign in on app.: Management (and Admin) for a Full account, My entries for a Basic one. Officials judging on the
    day sign in to the Digital Judge instead.
-->
<script lang="ts">
    import { store } from "@/actions/App/Http/Controllers/Auth/AuthenticatedSessionController";
    import Alert from "@/manage/components/Alert.svelte";
    import Field from "@/manage/components/Field.svelte";
    import LegalNotice from "@/manage/components/LegalNotice.svelte";
    import SubmitButton from "@/manage/components/SubmitButton.svelte";
    import { register } from "@/routes";
    import judge from "@/routes/judge";
    import password from "@/routes/password";
    import { Form, Link } from "@inertiajs/svelte";
</script>

<svelte:head>
    <title>Sign in - Scoring.Events</title>
</svelte:head>

<h1 class="a-title">Sign in</h1>
<p class="a-lead">Run your competitions, or enter one.</p>

<Form action={store()} resetOnError={["password"]} class="a-form">
    {#snippet children({ errors, processing })}
        {#if errors.auth}
            <Alert tone="danger" title="Couldn't sign you in"
                >{errors.auth}</Alert
            >
        {/if}

        <Field
            id="email"
            name="email"
            type="email"
            label="Email"
            autocomplete="username"
            required
            error={errors.email}
        />
        <Field
            id="password"
            name="password"
            type="password"
            label="Password"
            autocomplete="current-password"
            required
            error={errors.password}
        />

        <div class="flex items-center justify-between gap-4 text-sm">
            <label class="v2-check"
                ><input type="checkbox" name="remember" value="1" /> Remember me</label
            >
            <Link href={password.request()} class="v2-link">Forgot password?</Link>
        </div>

        <SubmitButton {processing}>Sign in</SubmitButton>
        <LegalNotice />
    {/snippet}
</Form>

<p class="a-aside">
    New here? <Link href={register()} class="v2-link">Create an account</Link>
</p>
<p class="mt-3 text-sm text-v2-muted">
    Judging today? <a href={judge.login().url} class="v2-link"
        >Go to Digital Judge</a
    >
</p>
