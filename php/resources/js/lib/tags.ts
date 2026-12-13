export const MAX_TAGS = 10;
export const MAX_TAG_LENGTH = 30;

/** Mirrors server normalization: trimmed, lowercase, at most 30 chars. */
export function normalizeTag(raw: string): string {
    return raw.trim().toLowerCase().slice(0, MAX_TAG_LENGTH);
}
