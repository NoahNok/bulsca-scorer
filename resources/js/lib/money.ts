/** Pounds, from the whole pence the server sends: 125000 as "£1,250.00" */
export function money(pence: number): string {
    return new Intl.NumberFormat("en-GB", { style: "currency", currency: "GBP" }).format(pence / 100);
}
