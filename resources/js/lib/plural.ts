/** "1 team", "2 teams". Give `many` when it isn't just an s: plural(2, "entry", "entries") */
export function plural(count: number, one: string, many = `${one}s`): string {
    return `${count} ${count === 1 ? one : many}`;
}
