<!--
    An account's type as badges, on Admin's Users list and a user's page: Full account or Basic
    account (amber: it can't use Management), and Admin in red.
-->
<script lang="ts">
    let { basic, admin }: { basic: boolean; admin: boolean } = $props();
</script>

<span class="inline-flex flex-wrap items-center gap-1">
    {#if basic}
        <span class="v2-badge is-provisional whitespace-nowrap">Basic account</span>
    {:else}
        <span class="v2-badge whitespace-nowrap">Full account</span>
    {/if}
    {#if admin}<span class="v2-badge is-danger whitespace-nowrap">Admin</span>{/if}
</span>
