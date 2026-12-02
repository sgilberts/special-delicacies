export function categoryTone(slug: string): string {
  switch (slug) {
    case "vip":
      return "text-amber-700 dark:text-amber-300";
    case "corporate":
      return "text-sky-700 dark:text-sky-300";
    case "school":
      return "text-emerald-700 dark:text-emerald-300";
    default:
      return "text-[var(--color-text)]";
  }
}

export function formatCrmDate(value: string | null | undefined): string {
  if (!value) return "—";
  const d = new Date(value);
  return Number.isNaN(d.getTime()) ? "—" : d.toLocaleDateString(undefined, { day: "2-digit", month: "short", year: "numeric" });
}

export function formatCrmDateTime(value: string | null | undefined): string {
  if (!value) return "—";
  const d = new Date(value);
  return Number.isNaN(d.getTime())
    ? "—"
    : d.toLocaleString(undefined, { day: "2-digit", month: "short", year: "numeric", hour: "2-digit", minute: "2-digit" });
}

export function formatMoney(currency?: string | null, amount?: string | number | null): string {
  const num = Number(amount ?? 0);
  const code = currency || "GHS";
  return `${code} ${Number.isFinite(num) ? num.toFixed(2) : "0.00"}`;
}

export function formatPoints(points: number | string | null | undefined): string {
  const num = Number(points ?? 0);
  return `${Number.isFinite(num) ? num.toLocaleString() : "0"} pts`;
}
