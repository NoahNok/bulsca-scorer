<!--
    My entries: the Online entries of whoever's signed in, and a Basic account's home, so it also points
    Officials to the Digital Judge.
-->
<script lang="ts">
    import EmptyState from "@/manage/components/EmptyState.svelte";

    let { judgeUrl }: { judgeUrl: string } = $props();
</script>

<svelte:head>
    <title>My entries - Scoring.Events</title>
</svelte:head>

<h1 class="mb-6 text-[1.75rem] font-extrabold uppercase">My entries</h1>

<EmptyState>You haven't entered a competition yet. To enter one, open the link its Organiser gave you.</EmptyState>

<p class="mt-6 text-sm text-v2-muted">
    Officiating? <a href={judgeUrl} class="v2-link">Go to Digital Judge</a>
</p>
