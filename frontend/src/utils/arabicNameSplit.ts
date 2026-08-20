/**
 * Splits personal names on whitespace while keeping Arabic "عبد" (and Latin
 * "Abd") merged with the following token.
 */
export function splitArabicAwareName(value: string): string[] {
  const trimmed = value.trim();
  if (!trimmed) return [];

  const tokens = trimmed.split(/\s+/).filter(Boolean);
  if (tokens.length === 0) return [trimmed];

  const parts: string[] = [];
  let i = 0;

  while (i < tokens.length) {
    const token = tokens[i];
    if (shouldMergeAbdWithNext(token) && i + 1 < tokens.length) {
      parts.push(`${token} ${tokens[i + 1]}`);
      i += 2;
      continue;
    }
    parts.push(token);
    i += 1;
  }

  return parts;
}

function shouldMergeAbdWithNext(token: string): boolean {
  const t = token.trim();
  if (!t) return false;
  if (t === "عبد") return true;
  return /^abd$/i.test(t);
}

export function splitColumnValue(
  value: string,
  mode: "delimiter" | "positions",
  delimiter: string,
  positions: number[],
  arabicNameAware: boolean
): string[] {
  if (mode === "positions" && positions.length > 0) {
    const sorted = [...positions].sort((a, b) => a - b);
    const parts: string[] = [];
    let start = 0;
    for (const pos of sorted) {
      parts.push(value.slice(start, pos).trim());
      start = pos;
    }
    parts.push(value.slice(start).trim());
    return parts;
  }

  if (mode === "delimiter" && delimiter) {
    if (arabicNameAware && delimiter === " ") {
      return splitArabicAwareName(value);
    }
    return value.split(delimiter).map((s) => s.trim());
  }

  return [value];
}
