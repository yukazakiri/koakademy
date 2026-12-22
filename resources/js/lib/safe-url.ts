function hasControlOrBackslash(value: string): boolean {
    for (let index = 0; index < value.length; index += 1) {
        const code = value.charCodeAt(index);
        if (code <= 0x1f || code === 0x7f || code === 0x5c) {
            return true;
        }
    }
    return false;
}

/**
 * Strictly validate legal notice and markdown URLs before rendering them in href attributes.
 * Rejects control characters, protocol-relative URLs, backslashes, and dangerous schemes
 * such as javascript:, data:, vbscript:, or file:.
 */
export function sanitizeLegalUrl(
    raw?: string | null,
    options: { allowRelative?: boolean; allowMailto?: boolean } = {},
): string | null {
    if (typeof raw !== "string") {
        return null;
    }

    const trimmed = raw.trim();
    if (trimmed === "" || trimmed.length > 2048) {
        return null;
    }

    // Reject ASCII control characters (including tabs/CR/LF used in scheme obfuscation) and backslashes.
    if (hasControlOrBackslash(trimmed)) {
        return null;
    }

    if (trimmed.startsWith("//")) {
        return null;
    }

    if (options.allowRelative && trimmed.startsWith("/")) {
        return trimmed;
    }

    if (options.allowRelative && trimmed.startsWith("#")) {
        return trimmed;
    }

    // Normalize whitespace/control check before scheme parsing.
    const schemeMatch = trimmed.match(/^([a-zA-Z][a-zA-Z0-9+.-]*):/);
    if (!schemeMatch) {
        return null;
    }

    const scheme = schemeMatch[1].toLowerCase();
    if (scheme === "mailto") {
        if (!options.allowMailto) {
            return null;
        }
        return /^mailto:[^\s]+@[^\s]+$/i.test(trimmed.split("?")[0]) ? trimmed : null;
    }

    if (scheme !== "http" && scheme !== "https") {
        return null;
    }

    if (!/^https?:\/\/[^/\s]/i.test(trimmed)) {
        return null;
    }

    try {
        const parsed = new URL(trimmed);
        if (
            (parsed.protocol !== "http:" && parsed.protocol !== "https:") ||
            parsed.hostname === "" ||
            parsed.username !== "" ||
            parsed.password !== ""
        ) {
            return null;
        }
        return trimmed;
    } catch {
        return null;
    }
}

export function isExternalHttpUrl(url: string): boolean {
    const safe = sanitizeLegalUrl(url);
    return safe !== null && /^https?:\/\//i.test(safe);
}
