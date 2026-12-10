/** Lowercase letters and digits only, so "PB-31", "pb 31" and "pb31" read alike. */
function normalise(text: string): string {
    return text.toLowerCase().replace(/[^a-z0-9]/g, '');
}

/** The separate tickets asked for: "31, 34" or "31 34" is two. */
function terms(query: string): string[] {
    return query
        .split(/[\s,]+/)
        .map(normalise)
        .filter((term) => term !== '');
}

/**
 * Whether a card matches the board's ticket filter. A number matches the
 * ticket number from its start ("3" finds 3 and 30 to 39 while typing), a key
 * with a number matches the whole identifier from its start. An empty filter
 * matches everything.
 */
export function matchesTicket(identifier: string, query: string): boolean {
    const wanted = terms(query);

    if (wanted.length === 0) {
        return true;
    }

    const full = normalise(identifier);
    const number = identifier.slice(identifier.lastIndexOf('-') + 1);

    return wanted.some((term) =>
        /^\d+$/.test(term) ? number.startsWith(term) : full.startsWith(term),
    );
}

/**
 * The ticket the filter names exactly, for opening it even when its card is
 * not on the board (an old Done card past the cap): "PB-31", "pb31", or "31"
 * on a project board. Null for anything else.
 */
export function ticketFromQuery(
    query: string,
    projectKey: string | null | undefined,
): string | null {
    const trimmed = query.trim();
    const keyed = trimmed.match(/^([a-z][a-z0-9]*?)[\s-]?(\d+)$/i);

    if (keyed) {
        return `${keyed[1].toUpperCase()}-${Number(keyed[2])}`;
    }

    if (projectKey && /^\d+$/.test(trimmed)) {
        return `${projectKey}-${Number(trimmed)}`;
    }

    return null;
}
