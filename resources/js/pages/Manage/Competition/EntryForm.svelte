<!--
    A competition's Entry form (manage.competitions.entry_form, Organisers only), under Entries & Leagues in
    CompetitionLayout: whether people can enter online and when, who enters and what they fill in, an optional
    Entry code, and limits that only warn. What most leave alone is folded away. One form, one Save. The link to share is beside it.
-->
<script lang="ts">
    import { update } from "@/actions/App/Http/Controllers/Manage/EntryFormController";
    import { confirm } from "@/lib/confirm";
    import { plural } from "@/lib/plural";
    import { toastError, toastSuccess } from "@/lib/toast.svelte";
    import Alert from "@/manage/components/Alert.svelte";
    import Field from "@/manage/components/Field.svelte";
    import Fold from "@/manage/components/Fold.svelte";
    import PageHeading from "@/manage/components/PageHeading.svelte";
    import SidebarPage from "@/manage/components/SidebarPage.svelte";
    import Switch from "@/manage/components/Switch.svelte";
    import UnsavedChanges from "@/manage/components/UnsavedChanges.svelte";
    import EntryFormStatus from "@/manage/entries/EntryFormStatus.svelte";
    import type { CompetitionHeader, EntryFormState } from "@/manage/types";
    import { closeOnBackdrop } from "@/manage/ui";
    import { entries } from "@/routes/manage/competitions";
    import { from_template, save_template } from "@/routes/manage/competitions/entry_form";
    import { Form, Link, router } from "@inertiajs/svelte";
    import { tick } from "svelte";

    type Enters = "club" | "team" | "individual";

    let {
        competition,
        form,
        status,
        link,
        newCode,
        started,
        previewUrl,
        templates,
        keepAtMost,
        questions,
        usesSeeds,
        hasLeagues,
        isPublic,
    }: {
        competition: CompetitionHeader;
        form: {
            enabled: boolean;
            show_enter: boolean;
            /** UK times, as a datetime-local input takes them */
            opens_at: string;
            closes_at: string;
            enters: Enters;
            ask_competitors: boolean;
            ask_leagues: boolean;
            ask_seeds: boolean;
            intro: string | null;
            contact_email: string | null;
            club_limit: number | null;
            team_limit: number | null;
            competitor_limit: number | null;
            code: string | null;
            /** Prices in pounds, as they're typed */
            club_price: string;
            team_price: string;
            competitor_price: string;
            how_to_pay: string | null;
            /** Y-m-d, or empty */
            pay_by: string;
            keep_months: number;
            remind_unsent: boolean;
            remind_sent_back: boolean;
            remind_waiting: boolean;
            remind_closed: boolean;
            remind_payment: boolean;
        };
        status: EntryFormState;
        /** The public page to share */
        link: string;
        /** A fresh Entry code, not saved */
        newCode: string;
        /** People have started entries, so who enters is fixed */
        started: boolean;
        /** Null until it's been saved */
        previewUrl: string | null;
        /** The organisation's Entry form templates. canSave is for its own Organisers, once the form's been saved */
        templates: { choices: { id: number; name: string }[]; canSave: boolean };
        /** Months. Less than 24 once entries have been sent */
        keepAtMost: number;
        /** Null until it's been saved */
        questions: { url: string; count: number } | null;
        usesSeeds: boolean;
        hasLeagues: boolean;
        /** The competition has public pages, for the Enter button to go on */
        isPublic: boolean;
    } = $props();

    const ENTERS: { id: Enters; label: string; hint: string }[] = [
        { id: "club", label: "Clubs", hint: "One person enters their club, with all its teams." },
        { id: "team", label: "Teams", hint: "One person enters a team, or a few." },
        { id: "individual", label: "Individuals", hint: "People enter themselves, or others, with no team." },
    ];

    // a price that doesn't apply isn't sent, so it's cleared
    const PRICES = [
        { name: "club_price", label: "Each club", for: ["club"] },
        { name: "team_price", label: "Each team", for: ["club", "team"] },
        { name: "competitor_price", label: "Each competitor", for: ["club", "team", "individual"] },
    ] as const satisfies { name: string; label: string; for: Enters[] }[];

    // svelte-ignore state_referenced_locally
    let enters = $state<Enters>(form.enters);
    // svelte-ignore state_referenced_locally
    let needsCode = $state(form.code !== null);
    // svelte-ignore state_referenced_locally
    let code = $state(form.code ?? newCode);

    let codeRow = $state<HTMLElement>();

    // What the folded parts are set to, as last saved
    const REMINDERS = ["remind_unsent", "remind_sent_back", "remind_waiting", "remind_closed", "remind_payment"] as const;
    const remindersOn = $derived(REMINDERS.filter((name) => form[name]).length);
    const limits = $derived(
        [
            form.club_limit && plural(form.club_limit, "club"),
            form.team_limit && plural(form.team_limit, "team"),
            form.competitor_limit && plural(form.competitor_limit, "competitor"),
        ].filter(Boolean),
    );

    let saveThenQuestions = $state<HTMLButtonElement>()!;

    // Setting the value from here fires nothing, so tell the form it changed
    async function generate() {
        code = newCode;
        await tick();
        codeRow?.querySelector("input")?.dispatchEvent(new Event("input", { bubbles: true }));
        // the next one, ready for another click
        router.reload({ only: ["newCode"] });
    }

    // Templates: starting from one replaces the form, so the page starts again with what comes back

    let templating = $state(false);

    async function startFrom(event: SubmitEvent) {
        event.preventDefault();
        const template = new FormData(event.currentTarget as HTMLFormElement).get("template");
        const ok =
            !previewUrl ||
            (await confirm({
                title: "Start again from this template?",
                description: "It replaces this form's settings and questions. Dates and the entry code stay as they are.",
                confirmLabel: "Replace",
                confirmVariant: "danger",
            }));
        if (!ok) return;
        router.post(
            from_template(competition.id),
            { template },
            {
                preserveState: "errors",
                onStart: () => (templating = true),
                onFinish: () => (templating = false),
                onError: (errors) => toastError("Not started", errors.template),
            },
        );
    }

    let dialog = $state<HTMLDialogElement>()!;
    let opened = $state(0);
    let replacing = $state("");

    function openSave() {
        opened++;
        replacing = "";
        dialog.showModal();
    }

    async function copy(text: string, what: string) {
        try {
            await navigator.clipboard.writeText(text);
            toastSuccess(`${what} copied`);
        } catch {
            toastError(`Couldn't copy the ${what.toLowerCase()}`, "Select it and copy it by hand.");
        }
    }

    const heading = "text-lg font-extrabold uppercase";
    const lead = "mt-[0.35rem] mb-4 text-[0.9375rem]/[1.6] text-v2-muted";
    const foldLead = "mb-4 text-[0.9375rem]/[1.6] text-v2-muted";
    const section = "border-t border-v2-border pt-6 mt-8 first:mt-0 first:border-0 first:pt-0";
    const fieldGrid = "grid gap-4 *:mt-0 sm:grid-cols-2";
</script>

<svelte:head>
    <title>Entry form - {competition.name} - Scoring.Events</title>
</svelte:head>

<PageHeading
    back={{ href: entries(competition.id).url, label: "Entries & Leagues" }}
    title="Entry form"
    lead="Let people enter online. Nothing joins the competition until you accept it."
>
    {#snippet badges()}<EntryFormStatus {status} />{/snippet}
    {#snippet actions()}
        {#if previewUrl}<Link href={previewUrl} class="v2-btn">Preview</Link>{/if}
    {/snippet}
</PageHeading>

<SidebarPage sticky>
    <Form action={update(competition.id)} options={{ preserveScroll: true }} setDefaultsOnSuccess>
        {#snippet children({ errors, processing, isDirty })}
            <section class={section} aria-labelledby="ef-when">
                <h3 id="ef-when" class="mb-4 {heading}">When</h3>
                <Switch name="enabled" label="Take entries online" checked={form.enabled} hint="While it's off, the link doesn't work." />
                <Switch
                    name="show_enter"
                    label="Show an Enter button"
                    checked={form.show_enter}
                    hint={isPublic
                        ? "On the competition's public pages, while entries are open. Turn it off if entering is by invitation, and share the link yourself."
                        : "This competition is private, so there's no button until it's public. The link still works."}
                />
                <div class="mt-5 {fieldGrid}">
                    <Field id="ef-opens_at" name="opens_at" type="datetime-local" label="Opens" value={form.opens_at} hint="UK time. Leave it empty to open straight away." error={errors.opens_at} />
                    <Field id="ef-closes_at" name="closes_at" type="datetime-local" label="Closes" value={form.closes_at} hint="UK time." error={errors.closes_at} />
                </div>
            </section>

            <section class={section} aria-labelledby="ef-who">
                <h3 id="ef-who" class="mb-4 {heading}">Who enters</h3>
                <div role="radiogroup" aria-labelledby="ef-who">
                    {#each ENTERS as option (option.id)}
                        <label class="v2-check items-start">
                            <input type="radio" name="enters" value={option.id} bind:group={enters} class="mt-[0.2rem] shrink-0" disabled={started && option.id !== form.enters} />
                            <span>
                                <span class="font-semibold">{option.label}</span>
                                <span class="v2-hint block">{option.hint}</span>
                            </span>
                        </label>
                    {/each}
                </div>
                {#if started}<p class="v2-hint mt-3">People have started entries, so this can't change.</p>{/if}
                {#if errors.enters}<p class="v2-error mt-2">{errors.enters}</p>{/if}
            </section>

            <section class={section} aria-labelledby="ef-ask">
                <h3 id="ef-ask" class={heading}>What they fill in</h3>
                <p class={lead}>Names are always asked for.</p>
                {#if enters === "individual"}
                    <!-- competitors are the entry itself, so keep what's saved for if they switch back -->
                    <input type="hidden" name="ask_competitors" value={form.ask_competitors ? 1 : 0} />
                {:else}
                    <Switch name="ask_competitors" label="Competitors in each team" checked={form.ask_competitors} />
                {/if}
                <Switch
                    name="ask_leagues"
                    label="Leagues"
                    checked={form.ask_leagues}
                    hint={hasLeagues ? undefined : "This competition has no leagues yet, so they won't be asked for until you add some."}
                />
                {#if usesSeeds}
                    <Switch name="ask_seeds" label="Seed times" checked={form.ask_seeds} hint="For the speed events that take them." />
                {/if}
            </section>

            <section class={section} aria-labelledby="ef-intro">
                <h3 id="ef-intro" class="mb-4 {heading}">Details</h3>
                <div class="v2-field">
                    <label for="ef-intro-text">What people should know</label>
                    <textarea
                        id="ef-intro-text"
                        name="intro"
                        class={["v2-input w-full", errors.intro && "is-invalid"]}
                        rows="6"
                        maxlength="5000"
                        aria-invalid={errors.intro ? "true" : undefined}
                        aria-describedby="ef-intro-hint">{form.intro ?? ""}</textarea
                    >
                    <span id="ef-intro-hint" class="v2-hint">Shown to anyone with the link, before they sign in.</span>
                    {#if errors.intro}<span class="v2-error">{errors.intro}</span>{/if}
                </div>
                <div class="mt-5 max-w-sm">
                    <Field id="ef-contact_email" name="contact_email" type="email" label="Contact email" value={form.contact_email ?? ""} maxlength={255} autocomplete="off" hint="For questions about entering. Shown to anyone with the link, and in emails about each entry." error={errors.contact_email} />
                </div>
            </section>

            <section class={section} aria-labelledby="ef-prices">
                <h3 id="ef-prices" class={heading}>Prices</h3>
                <p class={lead}>In pounds. Leave them empty if it's free. Changing one doesn't change what's already been sent.</p>
                <div class="grid gap-4 *:mt-0 sm:grid-cols-3">
                    {#each PRICES.filter((price) => (price.for as readonly Enters[]).includes(enters)) as price (price.name)}
                        <Field id="ef-{price.name}" name={price.name} label={price.label} value={form[price.name]} inputmode="decimal" placeholder="0.00" error={errors[price.name]} />
                    {/each}
                </div>
                <div class="v2-field">
                    <label for="ef-how-to-pay">How to pay</label>
                    <textarea id="ef-how-to-pay" name="how_to_pay" class={["v2-input w-full", errors.how_to_pay && "is-invalid"]} rows="3" maxlength="2000" aria-describedby="ef-how-to-pay-hint">{form.how_to_pay ?? ""}</textarea>
                    <span id="ef-how-to-pay-hint" class="v2-hint">Shown to anyone with the link, and on each entry, with a reference of its own to pay with. We don't take payments.</span>
                    {#if errors.how_to_pay}<span class="v2-error">{errors.how_to_pay}</span>{/if}
                </div>
                <div class="mt-5 max-w-sm">
                    <Field id="ef-pay_by" name="pay_by" type="date" label="Pay by" value={form.pay_by} hint="People are reminded around this date. Leave it empty for no automatic payment reminders." error={errors.pay_by} />
                </div>
            </section>

            <section class={section} aria-labelledby="ef-questions">
                <h3 id="ef-questions" class={heading}>Questions</h3>
                <p class={lead}>Ask for anything else you need, such as food, social numbers or shirts, with a price if there is one.</p>
                {#if questions}
                    <Link href={questions.url} class="v2-btn v2-btn-sm">{questions.count > 0 ? `Edit ${plural(questions.count, "question")}` : "Add questions"}</Link>
                {:else}
                    <!-- a plain button, as Enter in a field uses the form's first submit one -->
                    <button type="button" class="v2-btn v2-btn-sm" disabled={processing} onclick={() => saveThenQuestions.form?.requestSubmit(saveThenQuestions)}>Save and add questions</button>
                {/if}
                <div class="mt-5 max-w-sm">
                    <Field id="ef-keep_months" name="keep_months" type="number" label="Months to keep answers" value={String(form.keep_months)} min={1} max={keepAtMost} inputmode="numeric" hint="After the competition. Then they're deleted, but names and totals stay.{keepAtMost < 24 ? ' Entries have been sent, so this can only be made shorter.' : ''}" error={errors.keep_months} />
                </div>
            </section>

            <div class="mt-8 border-b border-v2-border">
            <Fold title="Entry code" state={form.code ?? "Off"} invalid={Boolean(errors.code)}>
                <Switch name="needs_code" label="Ask for a code" bind:checked={needsCode} hint="Only people you give it to can start an entry. Changing it doesn't affect anyone who already has." />
                {#if needsCode}
                    <div bind:this={codeRow} class="mt-5 max-w-sm">
                        <Field
                            id="ef-code-value"
                            name="code"
                            label="Code"
                            value={code}
                            oninput={(event) => (code = event.currentTarget.value)}
                            maxlength={20}
                            autocomplete="off"
                            autocapitalize="characters"
                            spellcheck={false}
                            style="text-transform: uppercase"
                            hint="4 to 20 letters and digits. Your own can be easier to guess than a generated one."
                            error={errors.code}
                        />
                        <div class="mt-3 flex gap-2">
                            <button type="button" class="v2-btn v2-btn-sm" onclick={generate}>Generate</button>
                            <button type="button" class="v2-btn v2-btn-sm" onclick={() => copy(code.trim().toUpperCase(), "Code")}>Copy</button>
                        </div>
                    </div>
                {/if}
            </Fold>

            <Fold title="Limits" state={limits.join(", ") || "None"} invalid={Boolean(errors.club_limit || errors.team_limit || errors.competitor_limit)}>
                <p class={foldLead}>You're warned when accepting an entry goes over one. People can still enter.</p>
                <div class="grid gap-4 *:mt-0 sm:grid-cols-3">
                    {#each [["club_limit", "Clubs"], ["team_limit", "Teams"], ["competitor_limit", "Competitors"]] as const as [name, label] (name)}
                        <Field id="ef-{name}" {name} type="number" {label} min={1} inputmode="numeric" placeholder="No limit" value={form[name] === null ? "" : String(form[name])} error={errors[name]} />
                    {/each}
                </div>
            </Fold>

            <Fold title="Reminder emails" state={remindersOn === REMINDERS.length ? "All on" : remindersOn === 0 ? "All off" : `${remindersOn} of ${REMINDERS.length} on`}>
                <p class={foldLead}>Sent between 09:00 and 20:00. People can turn off their own.</p>
                <Switch name="remind_unsent" label="Entries not sent" checked={form.remind_unsent} hint="7 days and 1 day before entries close, to anyone who hasn't sent theirs, or their changes to it. Also 3 days after you allow changes to an accepted entry, if they've started some but not sent them." />
                <Switch name="remind_sent_back" label="Entries you sent back" checked={form.remind_sent_back} hint="After 3 days, and 1 day before entries close, if they haven't sent it again." />
                <Switch name="remind_waiting" label="Entries to review" checked={form.remind_waiting} hint="To everyone who can review entries, once a day at most, when something new is waiting." />
                <Switch name="remind_closed" label="When entries close" checked={form.remind_closed} hint="To everyone who can review entries, with what's waiting." />
                <Switch name="remind_payment" label="Payment" checked={form.remind_payment} hint="7 days before the day to pay by, on it, and 7 days after, to anyone with something left to pay, whether or not you've accepted their entry." />
            </Fold>
            </div>

            <UnsavedChanges dirty={isDirty} />
            <div class="mt-8 flex items-center justify-end gap-4">
                {#if isDirty}<span class="text-sm font-semibold text-v2-muted">Unsaved changes</span>{/if}
                <button type="submit" class="v2-btn v2-btn-primary" disabled={processing}>Save entry form</button>
                {#if !questions}<button bind:this={saveThenQuestions} type="submit" name="then" value="questions" hidden>Save and add questions</button>{/if}
            </div>
        {/snippet}
    </Form>

    {#snippet sidebar()}
        <section aria-labelledby="ef-share">
            <h3 id="ef-share" class={heading}>Share</h3>
            {#if status === "off"}
                <p class={lead}>Turn on online entries and save to get the link.</p>
            {:else}
                <p class={lead}>Send this to the people you want to enter.</p>
                <p class="mb-3 rounded-lg bg-v2-sunk px-3 py-2 text-sm wrap-anywhere">{link}</p>
                <div class="flex flex-wrap gap-2">
                    <button type="button" class="v2-btn v2-btn-sm" onclick={() => copy(link, "Link")}>Copy link</button>
                    <a href={link} class="v2-btn v2-btn-sm" target="_blank" rel="noopener">Open</a>
                </div>
                {#if form.code}
                    <div class="mt-4">
                        <Alert tone="info">They'll need the code {form.code} too. It isn't shown on the page.</Alert>
                    </div>
                {/if}
            {/if}
        </section>
        {#if templates.canSave || (templates.choices.length > 0 && !started)}
            <section class="mt-8" aria-labelledby="ef-template">
                <h3 id="ef-template" class={heading}>Templates</h3>
                <p class={lead}>Reuse a form in another of your organisation's competitions.</p>
                {#if templates.choices.length > 0 && !started}
                    <form onsubmit={startFrom} class="mb-4">
                        <div class="v2-field">
                            <label for="ef-template-pick">Start from</label>
                            <select id="ef-template-pick" name="template" class="v2-input w-full">
                                {#each templates.choices as template (template.id)}<option value={template.id}>{template.name}</option>{/each}
                            </select>
                        </div>
                        <button type="submit" class="v2-btn v2-btn-sm mt-3" disabled={templating}>Use template</button>
                    </form>
                {/if}
                {#if templates.canSave}<button type="button" class="v2-btn v2-btn-sm" onclick={openSave}>Save as a template…</button>{/if}
            </section>
        {/if}
    {/snippet}
</SidebarPage>

<dialog bind:this={dialog} class="v2-modal" aria-labelledby="ef-save-title" onclick={closeOnBackdrop}>
    <h2 id="ef-save-title">Save as a template</h2>
    <p>It copies the form and its questions as you last saved them, without the dates or entry code. Forms already made from a template don't change.</p>
    {#key opened}
        <Form action={save_template(competition.id)} options={{ preserveScroll: true, preserveState: true }} onSuccess={() => dialog.close()}>
            {#snippet children({ errors, processing })}
                {#if templates.choices.length > 0}
                    <div class="v2-field mt-5">
                        <label for="ef-save-replace">Save to</label>
                        <select id="ef-save-replace" name="replace" class="v2-input w-full" bind:value={replacing}>
                            <option value="">A new template</option>
                            {#each templates.choices as template (template.id)}<option value={String(template.id)}>Replace {template.name}</option>{/each}
                        </select>
                        {#if errors.replace}<span class="v2-error">{errors.replace}</span>{/if}
                    </div>
                {/if}
                {#if !replacing}
                    <div class="mt-5">
                        <Field id="ef-save-name" name="name" label="Name" required maxlength={100} autocomplete="off" placeholder="League competition" error={errors.name} />
                    </div>
                {/if}
                <div class="mt-6 flex flex-wrap justify-end gap-2">
                    <button type="button" class="v2-btn" onclick={() => dialog.close()}>Cancel</button>
                    <button type="submit" class="v2-btn v2-btn-primary" disabled={processing}>{replacing ? "Replace template" : "Save template"}</button>
                </div>
            {/snippet}
        </Form>
    {/key}
</dialog>
