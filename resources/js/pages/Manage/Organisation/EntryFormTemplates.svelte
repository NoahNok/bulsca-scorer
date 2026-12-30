<!--
    An organisation's Entry form templates (manage.organisations.entry_forms, Organisers only), in
    OrganisationLayout. They're saved from a competition's Entry form; here they're renamed and deleted.
-->
<script lang="ts">
    import { destroy, update } from "@/actions/App/Http/Controllers/Manage/EntryFormTemplatesController";
    import { confirm } from "@/lib/confirm";
    import { plural } from "@/lib/plural";
    import EmptyState from "@/manage/components/EmptyState.svelte";
    import Field from "@/manage/components/Field.svelte";
    import RowTable, { rowLink } from "@/manage/components/RowTable.svelte";
    import type { OrganisationHeader } from "@/manage/types";
    import { closeOnBackdrop } from "@/manage/ui";
    import { Form, router } from "@inertiajs/svelte";

    type Template = { id: number; name: string; enters: "club" | "team" | "individual"; /** What each asks */ questions: string[] };

    let { organisation, templates }: { organisation: OrganisationHeader; templates: Template[] } = $props();

    const ENTERS: Record<Template["enters"], string> = { club: "Clubs enter", team: "Teams enter", individual: "Individuals enter" };

    let dialog: HTMLDialogElement;
    let editing = $state<Template | null>(null);
    let opened = $state(0);

    function open(template: Template) {
        editing = template;
        opened++;
        dialog.showModal();
    }

    async function remove(template: Template) {
        const ok = await confirm({
            title: `Delete ${template.name}?`,
            description: "Entry forms already made from it don't change. It can't be undone.",
            confirmLabel: "Delete",
            confirmVariant: "danger",
        });
        if (ok) router.delete(destroy({ organisation: organisation.id, template: template.id }), { preserveScroll: true, onSuccess: () => dialog.close() });
    }
</script>

<svelte:head>
    <title>Entry forms - {organisation.name} - Scoring.Events</title>
</svelte:head>

<h2 class="text-lg font-extrabold uppercase">Entry form templates</h2>
<p class="mt-[0.35rem] mb-5 text-[0.9375rem]/[1.6] text-v2-muted">
    A competition's entry form can start from one. Changing a template later doesn't change forms that started from it.
</p>

{#if templates.length > 0}
    <RowTable rows={templates} columns={["Entry form template"]}>
        {#snippet row(template)}
            <td>
                <button type="button" class={rowLink} onclick={() => open(template)}>{template.name}</button>
                <span class="block text-sm text-v2-muted">{ENTERS[template.enters]} · {template.questions.length > 0 ? plural(template.questions.length, "question") : "No questions"}</span>
            </td>
        {/snippet}
    </RowTable>
{:else}
    <EmptyState>No templates yet. Open a competition's entry form and choose “Save as a template”.</EmptyState>
{/if}

<dialog bind:this={dialog} class="v2-modal" aria-labelledby="t-title" onclick={closeOnBackdrop}>
    <h2 id="t-title">Entry form template</h2>
    {#if editing}
        {@const template = editing}
        {#if template.questions.length > 0}<p class="wrap-anywhere">Asks: {template.questions.join(", ")}.</p>{/if}
        <p>To change what it asks, change a competition's entry form and save it over this one.</p>
        {#key opened}
            <Form action={update({ organisation: organisation.id, template: template.id })} options={{ preserveScroll: true, preserveState: true }} onSuccess={() => dialog.close()}>
                {#snippet children({ errors, processing })}
                    <div class="mt-5">
                        <Field id="t-name" name="name" label="Name" value={template.name} required maxlength={100} autocomplete="off" error={errors.name} />
                    </div>
                    <div class="mt-6 flex flex-wrap items-center justify-between gap-2">
                        <button type="button" class="v2-btn v2-btn-ghost text-v2-danger-text" onclick={() => remove(template)}>Delete</button>
                        <span class="flex gap-2">
                            <button type="button" class="v2-btn" onclick={() => dialog.close()}>Cancel</button>
                            <button type="submit" class="v2-btn v2-btn-primary" disabled={processing}>Save</button>
                        </span>
                    </div>
                {/snippet}
            </Form>
        {/key}
    {/if}
</dialog>
