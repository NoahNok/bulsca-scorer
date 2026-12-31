/*
 * Answers to an Entry form's Questions, as the page that fills them in needs them. The server checks and prices
 * them again (App\\Services\\OnlineEntries): priceLines has to agree with EntryPrices, or the entry isn't sent.
 */
import { money } from "@/lib/money";
import type { Answers, EntryFormShape, EntryItem, EntryQuestion, PriceLine } from "@/manage/types";
import { KIND_LABEL } from "./items";

export const TYPE_LABEL: Record<EntryQuestion["type"], string> = {
    text: "Text",
    number: "Number",
    choice: "Choice",
    tick: "Tick box",
    date: "Date",
    quantity: "Quantity",
};

export function questionsFor(questions: EntryQuestion[], scope: string): EntryQuestion[] {
    return questions.filter((question) => question.scope === scope);
}

/** "£10.00 each", "+£5.00", or nothing if it's free */
export function priceOf(question: EntryQuestion): string {
    if (!question.unitPrice) return "";
    return question.type === "quantity" ? `${money(question.unitPrice)} each` : `+${money(question.unitPrice)}`;
}

/** An answer in words, or nothing if there isn't one */
export function answerText(question: EntryQuestion, answer: Answers[number] | undefined): string {
    if (answer === undefined || answer === "" || answer === false) return "";
    if (question.type === "tick") return "Yes";
    if (question.type === "choice") return question.choices.find((choice) => choice.id === answer)?.label ?? "";
    if (question.type === "date" && /^\d{4}-\d{2}-\d{2}$/.test(String(answer))) {
        return new Date(`${answer}T00:00:00Z`).toLocaleDateString("en-GB", { day: "numeric", month: "long", year: "numeric", timeZone: "UTC" });
    }
    return String(answer);
}

/** What one answer costs, for how many. Nothing until it's an answer the server would take */
function priced(question: EntryQuestion, answer: Answers[number] | undefined): Omit<PriceLine, "kind" | "amount"> | null {
    const key = `question.${question.id}`;

    if (question.type === "choice") {
        const choice = question.choices.find((choice) => choice.id === answer);
        return choice?.price ? { key: `${key}.${choice.id}`, label: `${question.label}: ${choice.label}`, quantity: 1, unit: choice.price } : null;
    }
    if (!question.unitPrice) return null;

    const quantity = question.type === "tick" ? Number(answer === true) : /^\d{1,5}$/.test(String(answer ?? "").trim()) ? Number(answer) : 0;
    return quantity > 0 ? { key, label: question.label, quantity, unit: question.unitPrice } : null;
}

export function priceLines(form: EntryFormShape, items: EntryItem[], answers: Answers): PriceLine[] {
    const lines = new Map<string, PriceLine>();
    const add = (kind: PriceLine["kind"], line: Omit<PriceLine, "kind" | "amount">) => {
        const quantity = (lines.get(line.key)?.quantity ?? 0) + line.quantity;
        lines.set(line.key, { ...line, kind, quantity, amount: quantity * line.unit });
    };

    const answered: Record<EntryQuestion["scope"], Answers[]> = { entry: [answers], team: [], competitor: [] };
    const visit = (item: EntryItem) => {
        const fee = form.fees[item.kind];
        if (fee) add("fee", { key: `fee.${item.kind}`, label: `${KIND_LABEL[item.kind]} entry`, quantity: 1, unit: fee });
        if (item.kind !== "club") answered[item.kind].push(item.answers ?? {});
        item.children.forEach(visit);
    };
    items.forEach(visit);

    for (const question of form.questions) {
        for (const given of answered[question.scope]) {
            const line = priced(question, given[question.id]);
            if (line) add("extra", line);
        }
    }

    return [...lines.values()];
}

export function totalOf(lines: PriceLine[]): number {
    return lines.reduce((total, line) => total + line.amount, 0);
}

/** Whether anything on the form costs anything */
export function hasPrices(form: EntryFormShape): boolean {
    return (
        form.levels.some((level) => form.fees[level]) ||
        form.questions.some((question) => question.unitPrice || question.choices.some((choice) => choice.price))
    );
}
