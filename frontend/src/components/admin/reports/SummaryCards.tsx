export type SummaryCard = {
  label: string;
  value: string;
  hint?: string;
  definition?: string;
  tone?: "up" | "down" | "flat" | "new";
};

const TONE_CLASS: Record<NonNullable<SummaryCard["tone"]>, string> = {
  up: "text-emerald-700 dark:text-emerald-300",
  down: "text-red-700 dark:text-red-300",
  flat: "text-[var(--color-text-secondary)]",
  new: "text-[var(--color-accent)]",
};

/** Metric cards used by the overview and every report summary. */
export default function SummaryCards({ cards, loading = false }: { cards: SummaryCard[]; loading?: boolean }) {
  if (loading && cards.length === 0) {
    return (
      <section className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4" aria-busy="true">
        {Array.from({ length: 4 }).map((_, index) => (
          <div key={index} className="h-28 animate-pulse rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)]" />
        ))}
      </section>
    );
  }

  return (
    <section className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
      {cards.map((card) => (
        <article key={card.label} className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] p-5 shadow-sm">
          <p className="text-sm font-semibold text-[var(--color-text-secondary)]" title={card.definition}>
            {card.label}
          </p>
          <p className="mt-3 text-2xl font-black tracking-tight text-[var(--color-text)]">{card.value}</p>
          {card.hint && <p className={`mt-1 text-xs ${card.tone ? TONE_CLASS[card.tone] : "text-[var(--color-text-secondary)]"}`}>{card.hint}</p>}
        </article>
      ))}
    </section>
  );
}
