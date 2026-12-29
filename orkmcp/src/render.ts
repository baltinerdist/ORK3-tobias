/**
 * A JSON answer as text of at most `max` characters. A list too long to fit is cut between rows and says how to
 * get the rest; the API's own cursor is held back until the last row has been shown, or rows would be lost.
 */
export function render(body: unknown, max: number, skipRows = 0): string {
  if (typeof body === 'string') return clip(body, max);
  const { links: _links, ...rest } = (body ?? {}) as { links?: unknown; data?: unknown; meta?: Record<string, unknown> };
  if (!Array.isArray(rest.data)) return clip(JSON.stringify(rest), max);

  const rows = rest.data.slice(skipRows);
  const whole = JSON.stringify({ ...rest, data: rows });
  if (whole.length <= max) return whole;

  let size = 400 + JSON.stringify(rest.meta ?? {}).length;
  let kept = 0;
  for (const row of rows) {
    size += JSON.stringify(row).length + 1;
    if (size > max) break;
    kept++;
  }
  if (!kept) return clip(whole, max);
  const { next_cursor: _cursor, ...meta } = rest.meta ?? {};
  const next = skipRows + kept;
  return JSON.stringify({
    data: rows.slice(0, kept),
    meta,
    cut: `Rows ${skipRows + 1} to ${next} of the ${rest.data.length} in this answer. For the rest, repeat the call with skip_rows ${next}, or narrow it.`,
  });
}

function clip(text: string, max: number): string {
  return text.length <= max ? text : `${text.slice(0, max)}\n[Cut at ${max} of ${text.length} characters. Ask for less.]`;
}
