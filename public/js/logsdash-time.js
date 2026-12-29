// Format stored ISO-8601 event instants using the ADMIN viewer's time zone.
// Visitor-reported time zones are deliberately never passed to this module.
const COMPONENTS = { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23' };

function partsFor(date, timeZone) {
  const options = timeZone ? { ...COMPONENTS, timeZone } : COMPONENTS;
  const parts = new Intl.DateTimeFormat('en-GB', options).formatToParts(date);
  return Object.fromEntries(parts.filter(({ type }) => type !== 'literal').map(({ type, value }) => [type, value]));
}

function dateKey(parts) {
  return `${parts.year}-${parts.month}-${parts.day}`;
}

export function formatLogTime(iso, { now = new Date(), timeZone } = {}) {
  if (typeof iso !== 'string' || !/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/.test(iso)) {
    return null; // Never guess the time zone of a naive timestamp.
  }
  const instant = new Date(iso);
  const current = now instanceof Date ? now : new Date(now);
  if (Number.isNaN(instant.getTime()) || Number.isNaN(current.getTime())) return null;
  const p = partsFor(instant, timeZone);
  const today = partsFor(current, timeZone);
  const calendar = `${p.day}.${p.month}.${p.year}`;
  const clock = `${p.hour}:${p.minute}:${p.second}`;
  const yesterday = new Date(Date.UTC(Number(today.year), Number(today.month) - 1, Number(today.day) - 1))
    .toISOString().slice(0, 10);
  const label = dateKey(p) === dateKey(today) ? 'Bugun'
    : dateKey(p) === yesterday ? 'Kecha' : calendar;
  return { text: `${label}, ${clock}`, exact: `${calendar}, ${clock}` };
}
