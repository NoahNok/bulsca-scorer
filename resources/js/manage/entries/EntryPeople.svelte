<!--
    Who can change an Online entry, on its own page (manage.my_entries.show). Its owner invites helpers by email,
    removes them, or hands it over to one. A helper sees who's on it, and can leave.
-->
<script lang="ts" module>
    export type People = {
        accounts: { id: number; name: string; email: string; owner: boolean; you: boolean }[];
        /** Not answered yet. Only the owner is sent them */
        invites: { id: string; email: string }[];
        /** They're the owner */
        manages: boolean;
        canInvite: boolean;
    };
</script>

<script lang="ts">
    import { confirm } from "@/lib/confirm";
    import { toastError } from "@/lib/toast.svelte";
    import Field from "@/manage/components/Field.svelte";
    import { cancel_invite, hand_over, invite, remove } from "@/routes/manage/my_entries/people";
    import { Form, router } from "@inertiajs/svelte";

    let { entry, people }: { entry: string; people: People } = $props();

    type Account = People["accounts"][number];

    let processing = $state(false);
    // The page keeps what's being typed in the entry
    const during = {
        preserveScroll: true,
        preserveState: true,
        onStart: () => (processing = true),
        onFinish: () => (processing = false),
        onError: () => toastError("That didn't work", "Reload the page and try again."),
    };

    async function removeHelper(account: Account) {
        const ok = await confirm({
            title: account.you ? "Leave this entry?" : `Remove ${account.name}?`,
            description: account.you ? "You won't be able to see it or change it any more, unless you're invited again." : "They won't be able to see this entry or change it any more.",
            confirmLabel: account.you ? "Leave" : "Remove",
            confirmVariant: "danger",
        });
        if (ok) router.delete(remove({ entry, user: account.id }), during);
    }

    async function handOver(account: Account) {
        const ok = await confirm({
            title: `Hand this entry over to ${account.name}?`,
            description: "They'll manage who's on it, and can remove you. You can still change it, send it and withdraw it.",
            confirmLabel: "Hand over",
        });
        if (ok) router.post(hand_over({ entry, user: account.id }), {}, during);
    }
</script>

{#if people.accounts.length > 1 || people.invites.length > 0 || people.canInvite}
    <section class="mt-10" aria-labelledby="people">
        <h2 id="people" class="text-lg font-extrabold uppercase">Who can change this</h2>
        <ul class="mt-2 border-b border-v2-border">
            {#each people.accounts as account (account.id)}
                <li class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-t border-v2-border py-3">
                    <div class="min-w-0">
                        <p class="font-semibold wrap-anywhere">
                            {account.name}{account.you ? " (you)" : ""}
                            {#if account.owner && people.accounts.length > 1}<span class="v2-badge ml-1">Owner</span>{/if}
                        </p>
                        <p class="text-sm wrap-anywhere text-v2-muted">{account.email}</p>
                    </div>
                    {#if !account.owner && (people.manages || account.you)}
                        <div class="flex flex-wrap gap-2">
                            {#if people.manages}
                                <button type="button" class="v2-btn v2-btn-sm" disabled={processing} onclick={() => handOver(account)}>Hand over<span class="sr-only"> to {account.name}</span></button>
                            {/if}
                            <button type="button" class="v2-btn v2-btn-sm v2-btn-ghost text-v2-danger-text" disabled={processing} onclick={() => removeHelper(account)}>
                                {#if account.you}Leave{:else}Remove<span class="sr-only"> {account.name}</span>{/if}
                            </button>
                        </div>
                    {/if}
                </li>
            {/each}
            {#each people.invites as invited (invited.id)}
                <li class="flex flex-wrap items-center justify-between gap-x-4 gap-y-2 border-t border-v2-border py-3">
                    <p class="min-w-0 wrap-anywhere">{invited.email} <span class="v2-badge is-provisional ml-1">Invited</span></p>
                    <button type="button" class="v2-btn v2-btn-sm v2-btn-ghost" disabled={processing} onclick={() => router.delete(cancel_invite({ entry, invite: invited.id }), during)}>
                        Cancel invite<span class="sr-only"> to {invited.email}</span>
                    </button>
                </li>
            {/each}
        </ul>
        {#if people.canInvite}
            <Form action={invite(entry)} options={{ preserveScroll: true, preserveState: true }} resetOnSuccess class="mt-4">
                {#snippet children({ errors, processing: inviting })}
                    <div class="flex max-w-md items-end gap-2">
                        <div class="min-w-0 flex-1">
                            <Field id="invite-email" name="email" type="email" label="Invite someone to help" placeholder="name@example.com" required maxlength={255} autocomplete="off" />
                        </div>
                        <button type="submit" class="v2-btn h-11" disabled={inviting}>Invite</button>
                    </div>
                    {#if errors.email}<p class="v2-error mt-2" role="alert">{errors.email}</p>{/if}
                    <p class="v2-hint mt-2">They can see everything in this entry, change it, send it and withdraw it.</p>
                {/snippet}
            </Form>
        {/if}
    </section>
{/if}
