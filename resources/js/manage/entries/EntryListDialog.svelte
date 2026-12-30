<!--
    Filling in an Online entry from a pasted list or a CSV: paste it, match its columns, then check what it makes
    before using it. The server reads it and saves nothing (MyEntriesController::readList); `onuse` hands the
    page the entry's new items. Bind it and call open().
-->
<script lang="ts">
    import { readList } from "@/actions/App/Http/Controllers/Manage/MyEntriesController";
    import { plural } from "@/lib/plural";
    import Alert from "@/manage/components/Alert.svelte";
    import type { EntryFormShape, EntryItem } from "@/manage/types";
    import { useHttp } from "@inertiajs/svelte";
    import { tick } from "svelte";
    import EntryItemList from "./EntryItemList.svelte";

    /** From App\Services\OnlineEntries\EntryList */
    type Read = {
        fields: { id: string; label: string }[];
        header: boolean;
        columns: { heading: string; sample: string[]; field: string | null }[];
        /** The whole entry, with the list in it */
        items: EntryItem[];
        /** From the list */
        made: { team: number; competitor: number };
        problems: { row: number; message: string }[];
    };

    let {
        entry,
        form,
        items,
        onuse,
    }: {
        entry: string;
        form: EntryFormShape;
        /** What's in the entry now */
        items: EntryItem[];
        onuse: (items: EntryItem[]) => void;
    } = $props();

    const SHOWN = 20;

    let dialog: HTMLDialogElement;
    let text = $state("");
    let replace = $state(false);
    let error = $state("");
    let read = $state<Read | null>(null);
    /** Null until they change one, so the server works it out */
    let header = $state<boolean | null>(null);
    let columns = $state<(string | null)[] | null>(null);
    let title = $state<HTMLElement>();

    const named = (item: EntryItem): boolean => (item.kind !== "club" && item.name.trim() !== "") || item.children.some(named);
    const started = $derived(items.some(named));

    export function open() {
        text = "";
        error = "";
        replace = false;
        back();
        dialog.showModal();
    }

    function back() {
        read = null;
        header = null;
        columns = null;
    }

    async function choose(event: Event & { currentTarget: HTMLInputElement }) {
        const file = event.currentTarget.files?.[0];
        event.currentTarget.value = ""; // so the same one can be picked again
        if (!file) return;
        error = "";
        if (file.size > 1_000_000) {
            error = "That file is too big.";
            return;
        }
        const bytes = new Uint8Array(await file.arrayBuffer());
        // a spreadsheet's own file, not text
        if (bytes.includes(0)) {
            error = "That isn't a CSV. In your spreadsheet, choose Save as or Download, then CSV.";
            return;
        }
        try {
            text = new TextDecoder("utf-8", { fatal: true }).decode(bytes);
        } catch {
            text = new TextDecoder("windows-1252").decode(bytes); // what Excel saves by default
        }
        check();
    }

    const http = useHttp<{}, Read>().transform(() => ({ text, replace, header, columns, items: $state.snapshot(items) }));

    async function check() {
        const first = read === null;
        error = "";
        http.clearErrors();
        // nothing comes back when it's refused, with why in http.errors
        const found = await http.post(readList(entry).url).catch(() => undefined);
        if (!found) {
            const errors = http.errors as Record<string, string>;
            error = errors.text ?? errors.items ?? "It couldn't be read. Try again.";
            return;
        }
        read = found;
        if (first) {
            await tick();
            title?.focus();
        }
    }

    function match(index: number, field: string) {
        columns = read!.columns.map((column, i) => (i === index ? field || null : column.field));
        check();
    }

    function setHeader(on: boolean) {
        header = on;
        columns = null;
        check();
    }

    function use() {
        onuse(read!.items);
        dialog.close();
    }

    const nameKinds = $derived(form.levels.filter((level) => level !== "club"));
    const made = $derived(
        read
            ? [read.made.team && plural(read.made.team, "team"), read.made.competitor && plural(read.made.competitor, "competitor")].filter(Boolean).join(" and ")
            : "",
    );
</script>

<dialog bind:this={dialog} class="v2-modal max-w-3xl!" aria-labelledby="list-title">
    <h2 id="list-title" bind:this={title} tabindex="-1" class="outline-none">{read ? "Check your list" : "Paste a list or CSV"}</h2>

    {#if !read}
        <p>
            Copy it from a spreadsheet, or choose a CSV file. Put each {form.levels.includes("competitor") ? "competitor" : "team"} on their own row{form.levels.includes("competitor") && form.levels.includes("team")
                ? ", with their team beside them"
                : ""}. You can check it before it's used.
        </p>
        <div class="v2-field mt-5">
            <label for="list-text">Your list</label>
            <textarea
                id="list-text"
                class={["v2-input h-auto w-full py-2 font-mono text-sm whitespace-pre", error && "is-invalid"]}
                rows="9"
                spellcheck="false"
                aria-describedby={error ? "list-error" : undefined}
                bind:value={text}
            ></textarea>
        </div>
        <label class="v2-btn v2-btn-sm mt-3 cursor-pointer focus-within:outline-2 focus-within:outline-v2-teal-text">
            Choose a CSV file
            <input type="file" accept=".csv,.tsv,.txt,text/csv,text/plain" class="sr-only" onchange={choose} />
        </label>
        {#if started}
            <fieldset class="mt-5">
                <legend class="mb-1 text-sm font-semibold">What's already in your entry</legend>
                <label class="v2-check"><input type="radio" name="list-replace" value={false} bind:group={replace} /> <span>Keep it, and add the list to it</span></label>
                <label class="v2-check"><input type="radio" name="list-replace" value={true} bind:group={replace} /> <span>Replace it with the list</span></label>
            </fieldset>
        {/if}
        {#if error}<p id="list-error" class="v2-error mt-3" role="alert">{error}</p>{/if}
        <div class="mt-6 flex flex-wrap justify-end gap-2">
            <button type="button" class="v2-btn" onclick={() => dialog.close()}>Cancel</button>
            <button type="button" class="v2-btn v2-btn-primary" disabled={http.processing || !text.trim()} onclick={check}>Next</button>
        </div>
    {:else}
        <section aria-labelledby="list-columns">
            <h3 id="list-columns" class="mt-4 text-base!">Columns</h3>
            <label class="v2-check mb-3"><input type="checkbox" checked={read.header} disabled={http.processing} onchange={(event) => setHeader(event.currentTarget.checked)} /> <span>The first row is headings</span></label>
            <div class="grid gap-4 *:mt-0 sm:grid-cols-2">
                {#each read.columns as column, i (i)}
                    <div class="v2-field">
                        <label for="list-column-{i}" class="wrap-anywhere">{column.heading || `Column ${i + 1}`}</label>
                        <select id="list-column-{i}" class="v2-input w-full" value={column.field ?? ""} disabled={http.processing} aria-describedby="list-sample-{i}" onchange={(event) => match(i, event.currentTarget.value)}>
                            <option value="">Don't use</option>
                            {#each read.fields as field (field.id)}<option value={field.id}>{field.label}</option>{/each}
                        </select>
                        <span id="list-sample-{i}" class="v2-hint wrap-anywhere">{column.sample.length > 0 ? `Such as ${column.sample.join(", ")}` : "Empty"}</span>
                    </div>
                {/each}
            </div>
        </section>

        <div class="mt-6" role="status">
            {#if made}
                <p>Your list has {made}.</p>
            {:else}
                <Alert tone="warning">Nothing to add yet. Choose which {nameKinds.length > 1 ? "columns have" : "column has"} the {nameKinds.join(" and ")} names.</Alert>
            {/if}
        </div>

        {#if made && read.problems.length > 0}
            <div class="mt-4">
                <Alert tone="warning" title="{plural(read.problems.length, 'thing')} to put right">
                    You can fix these in your spreadsheet and paste it again, or in your entry after.
                    <ul class="mt-2">
                        {#each read.problems.slice(0, SHOWN) as problem, i (i)}<li class="wrap-anywhere"><strong>Row {problem.row}:</strong> {problem.message}</li>{/each}
                    </ul>
                    {#if read.problems.length > SHOWN}<p class="mt-1">And {read.problems.length - SHOWN} more.</p>{/if}
                </Alert>
            </div>
        {/if}

        {#if made}
            <section class="mt-6" aria-labelledby="list-preview">
                <h3 id="list-preview" class="text-base!">Your entry with this list</h3>
                <!-- svelte-ignore a11y_no_noninteractive_tabindex (so it scrolls from the keyboard) -->
                <div class="max-h-80 overflow-y-auto" tabindex="0" role="region" aria-labelledby="list-preview"><EntryItemList items={read.items} {form} /></div>
            </section>
        {/if}

        {#if error}<p class="v2-error mt-3" role="alert">{error}</p>{/if}
        <div class="mt-6 flex flex-wrap justify-end gap-2">
            <button type="button" class="v2-btn" onclick={() => dialog.close()}>Cancel</button>
            <button type="button" class="v2-btn" onclick={back}>Back</button>
            <button type="button" class="v2-btn v2-btn-primary" disabled={http.processing || !made} onclick={use}>Use this list</button>
        </div>
    {/if}
</dialog>
