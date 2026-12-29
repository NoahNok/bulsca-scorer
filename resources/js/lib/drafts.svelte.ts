import { onMount } from "svelte";

const PREFIX = "judge-draft:";

// A competition is over in a day or two, so anything older has been forgotten about
const MAX_AGE_MS = 7 * 24 * 60 * 60 * 1000;

type Fields = Record<string, unknown>;

type StoredDraft = {
    at: number;
    /** what was saved on the server when these changes were made */
    saved: Fields;
    /** what the Official had entered */
    entered: Fields;
};

export type DraftPart = {
    /** What the draft is for, from `draftKey` */
    key: string;
    /** What's saved on the server, by field. Only these fields are ever restored */
    saved: Fields;
    /** What's on the page now, by field. Read in an effect, so it's saved as it changes */
    entered: () => Fields;
    /** Puts values on the page: a restored draft, or what's saved once it's discarded */
    fill: (fields: Fields) => void;
};

/** Always starts with the user, as phones get shared and nobody should see someone else's draft. */
export function draftKey(userId: number, ...parts: (string | number)[]): string {
    return PREFIX + [userId, ...parts].join(":");
}

/** Blank inputs are "", null or missing depending on where they came from, and all mean nothing entered */
const normalise = (value: unknown) => JSON.stringify(value === "" ? null : (value ?? null));

const same = (a: unknown, b: unknown) => normalise(a) === normalise(b);

const copy = (fields: Fields): Fields => JSON.parse(JSON.stringify(fields));

function read(key: string): StoredDraft | null {
    try {
        const draft = JSON.parse(localStorage.getItem(key) ?? "null");
        return draft?.saved && draft?.entered ? draft : null;
    } catch {
        return null; // storage blocked, or not something we wrote
    }
}

function remove(key: string) {
    try {
        localStorage.removeItem(key);
    } catch {
        // storage blocked: nothing was stored either
    }
}

function removeOld() {
    try {
        for (const key of Object.keys(localStorage)) {
            if (key.startsWith(PREFIX) && !(Date.now() - (read(key)?.at ?? 0) < MAX_AGE_MS)) remove(key);
        }
    } catch {
        // storage blocked
    }
}

/**
 * Keeps what an Official has entered but not submitted on the device (localStorage), so a refresh, a
 * closed tab or no signal doesn't lose it. Create it while a marking page initialises and show
 * `DraftNotice`; call `finish()` once the submission is saved.
 *
 * Restoring goes field by field. A field someone else has saved since the draft was made shows what's
 * saved, never the draft's older value, and sets `overtaken` so the page can say so.
 */
export class Drafts {
    #parts: DraftPart[];
    #ready = $state(false);
    #finished = false;

    /** Unsent changes from an earlier visit were put back on the page */
    restored = $state(false);
    /** Something in the draft was left out, as it's been changed on the server since */
    overtaken = $state(false);
    /** There are changes that haven't been submitted */
    unsent = $state(false);
    /** Those changes are stored on this device. False when storage is blocked or full */
    stored = $state(false);

    constructor(parts: () => DraftPart[]) {
        // copied, as pages edit the props these come from
        this.#parts = parts().map((part) => ({ ...part, saved: copy(part.saved) }));

        // once mounted, as the server renders the page without a draft
        onMount(() => {
            removeOld();
            for (const part of this.#parts) this.#restore(part);
            this.#ready = true;
        });

        $effect(() => {
            if (!this.#ready) return;
            // every part is read each time, so each stays tracked
            const entered = this.#parts.map((part) => copy(part.entered()));
            if (!this.#finished) this.#store(entered);
        });
    }

    #restore(part: DraftPart) {
        const draft = read(part.key);
        if (!draft) return;

        const fields = copy(part.saved);
        let restored = false;

        for (const [field, saved] of Object.entries(part.saved)) {
            const entered = draft.entered[field];

            // not changed in the draft, or it's been saved since
            if (same(entered, draft.saved[field]) || same(entered, saved)) continue;

            if (same(saved, draft.saved[field])) {
                fields[field] = entered;
                restored = true;
            } else {
                this.overtaken = true;
            }
        }

        if (restored) {
            part.fill(fields);
            this.restored = true;
        }
    }

    #store(entered: Fields[]) {
        let unsent = false;
        let stored = true;

        this.#parts.forEach((part, i) => {
            if (Object.keys(part.saved).every((field) => same(entered[i][field], part.saved[field]))) {
                remove(part.key);
                return;
            }

            unsent = true;
            const draft: StoredDraft = { at: Date.now(), saved: part.saved, entered: entered[i] };

            try {
                localStorage.setItem(part.key, JSON.stringify(draft));
            } catch {
                stored = false; // blocked or full
            }
        });

        this.unsent = unsent;
        this.stored = unsent && stored;
    }

    /** Back to what's saved on the server. */
    discard() {
        for (const part of this.#parts) part.fill(copy(part.saved));
        this.dismiss();
    }

    dismiss() {
        this.restored = false;
        this.overtaken = false;
    }

    /** The submission is saved, so there's nothing left to keep. */
    finish() {
        this.#finished = true;
        for (const part of this.#parts) remove(part.key);
        this.unsent = false;
        this.stored = false;
        this.dismiss();
    }
}
