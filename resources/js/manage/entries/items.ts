import type { EntryFormShape, EntryItem } from "@/manage/types";
import { tick } from "svelte";

export const KIND_LABEL: Record<EntryItem["kind"], string> = { club: "Club", team: "Team", competitor: "Competitor" };

/** Not crypto.randomUUID, which plain http (a phone on the LAN in development) doesn't have */
export function newId(): string {
    return Array.from(crypto.getRandomValues(new Uint8Array(16)), (byte) => byte.toString(16).padStart(2, "0")).join("");
}

export function newItem(kind: EntryItem["kind"]): EntryItem {
    return { id: newId(), kind, name: "", leagues: [], seeds: {}, answers: {}, children: [] };
}

/** Its name box, once it's on the page */
export async function focusName(item: EntryItem) {
    await focusField(`${item.id}-name`);
}

/** Focuses one of the form's fields by its id, unfolding the team it's in */
export async function focusField(id: string) {
    await tick();
    const field = document.getElementById(id);
    for (let fold = field?.closest("details"); fold; fold = fold.parentElement?.closest("details")) fold.open = true;
    field?.focus();
}

export function countCompetitors(items: EntryItem[]): number {
    return items.reduce((count, item) => count + (item.kind === "competitor" ? 1 : 0) + countCompetitors(item.children), 0);
}

/** Something's wrong with it, or with anything in it. Errors are by "<item id>.<field>" */
export function hasErrors(item: EntryItem, errors: Record<string, string>): boolean {
    return Object.keys(errors).some((key) => key.startsWith(`${item.id}.`)) || item.children.some((child) => hasErrors(child, errors));
}

/** Teams with nobody in them yet, on a form that asks who's in each */
export function emptyTeams(form: EntryFormShape, items: EntryItem[]): EntryItem[] {
    return items.flatMap((item) => [
        ...(item.kind === "team" && childKind(form, item) && item.children.length === 0 ? [item] : []),
        ...emptyTeams(form, item.children),
    ]);
}

/** The server's items as the page edits them: its own copy, with no seeds or answers as {} rather than PHP's [] */
export function editable(items: EntryItem[]): EntryItem[] {
    return items.map((item) => ({ ...item, leagues: [...item.leagues], seeds: { ...item.seeds }, answers: { ...item.answers }, children: editable(item.children) }));
}

/** Competitors in a team are in its leagues, so only a team, or someone entering alone, is asked */
export function takesLeagues(form: EntryFormShape, item: EntryItem): boolean {
    return form.leagues.length > 0 && (item.kind === "team" || (item.kind === "competitor" && form.levels[0] === "competitor"));
}

export function eventsFor(form: EntryFormShape, item: EntryItem) {
    return form.events.filter((event) => event.kind === item.kind);
}

/** The kind that goes inside this one, if any does */
export function childKind(form: EntryFormShape, item: EntryItem): EntryItem["kind"] | undefined {
    return form.levels[form.levels.indexOf(item.kind) + 1];
}
