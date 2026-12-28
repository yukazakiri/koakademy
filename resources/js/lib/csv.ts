/** Quote CSV values and neutralize spreadsheet formulas in untrusted text. */
export function escapeCsvCell(value: unknown): string {
    let text = String(value ?? "");
    if (typeof value === "string" && /^[\s\uFEFF]*[=+\-@]|^[\t\r\n]/u.test(text)) {
        text = "'" + text;
    }

    return `"${text.replace(/"/g, '""')}"`;
}
