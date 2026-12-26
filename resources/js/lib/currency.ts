export type SupportedCurrencyCode = "PHP" | "USD" | "EUR" | "GBP" | "JPY" | "SGD" | "AUD" | "CAD";

export interface CurrencyDefinition {
    code: SupportedCurrencyCode;
    symbol: string;
    label: string;
    decimals: number;
    locale: string;
    optionLabel: string;
}

export const SUPPORTED_CURRENCIES: readonly CurrencyDefinition[] = [
    { code: "PHP", symbol: "₱", label: "Philippine Peso", decimals: 2, locale: "en-PH", optionLabel: "PHP ₱ - Philippine Peso" },
    { code: "USD", symbol: "$", label: "US Dollar", decimals: 2, locale: "en-US", optionLabel: "USD $ - US Dollar" },
    { code: "EUR", symbol: "€", label: "Euro", decimals: 2, locale: "en-IE", optionLabel: "EUR € - Euro" },
    { code: "GBP", symbol: "£", label: "British Pound", decimals: 2, locale: "en-GB", optionLabel: "GBP £ - British Pound" },
    { code: "JPY", symbol: "¥", label: "Japanese Yen", decimals: 0, locale: "ja-JP", optionLabel: "JPY ¥ - Japanese Yen" },
    { code: "SGD", symbol: "S$", label: "Singapore Dollar", decimals: 2, locale: "en-SG", optionLabel: "SGD S$ - Singapore Dollar" },
    { code: "AUD", symbol: "A$", label: "Australian Dollar", decimals: 2, locale: "en-AU", optionLabel: "AUD A$ - Australian Dollar" },
    { code: "CAD", symbol: "CA$", label: "Canadian Dollar", decimals: 2, locale: "en-CA", optionLabel: "CAD CA$ - Canadian Dollar" },
] as const;

const CURRENCY_MAP: Record<string, CurrencyDefinition> = Object.fromEntries(
    SUPPORTED_CURRENCIES.map((definition) => [definition.code, definition]),
);

export function normalizeCurrencyCode(code?: string | null): SupportedCurrencyCode {
    const candidate = (code ?? "").trim().toUpperCase();
    return (CURRENCY_MAP[candidate]?.code ?? "PHP") as SupportedCurrencyCode;
}

export function getCurrencyDefinition(code?: string | null): CurrencyDefinition {
    return CURRENCY_MAP[normalizeCurrencyCode(code)];
}

export function getCurrencySymbol(code?: string | null): string {
    return getCurrencyDefinition(code).symbol;
}

export function getCurrencyDecimals(code?: string | null): number {
    return getCurrencyDefinition(code).decimals;
}

export function formatCurrencyAmount(amount: number | string | null | undefined, code?: string | null): string {
    const def = getCurrencyDefinition(code);
    const numeric = typeof amount === "number" ? amount : Number(amount ?? 0);
    const safe = Number.isFinite(numeric) ? numeric : 0;
    const formatted = new Intl.NumberFormat(def.locale, {
        minimumFractionDigits: def.decimals,
        maximumFractionDigits: def.decimals,
    }).format(Math.abs(safe));

    return `${safe < 0 ? "-" : ""}${def.symbol}${formatted}`;
}

const RECOGNIZED_CURRENCY_CODES_PATTERN = new RegExp(
    `^(?:${SUPPORTED_CURRENCIES.map((definition) => definition.code).join("|")})(?=[\\s\\d.,()+-]|$)`,
    "i",
);

export function parseCurrencyAmount(raw: string): number {
    const trimmed = raw.trim();
    if (!trimmed) return Number.NaN;
    const withoutDecoration = trimmed
        .replace(/(?:CA|A|S)\$/gi, "")
        .replace(/[₱$€£¥,\s]/g, "")
        .replace(RECOGNIZED_CURRENCY_CODES_PATTERN, "");
    const isParentheticalNegative = /^\(.*\)$/.test(withoutDecoration);
    const cleaned = (isParentheticalNegative ? withoutDecoration.slice(1, -1) : withoutDecoration)
        .replace(/(?:CA|A|S)\$/gi, "")
        .replace(/[₱$€£¥,\s]/g, "")
        .replace(RECOGNIZED_CURRENCY_CODES_PATTERN, "")
        .trim();
    if (!cleaned || !/^[+-]?(?:\d+\.?\d*|\.\d+)$/.test(cleaned)) {
        return Number.NaN;
    }
    const value = Number(cleaned);
    if (!Number.isFinite(value)) return Number.NaN;
    return isParentheticalNegative ? -Math.abs(value) : value;
}
