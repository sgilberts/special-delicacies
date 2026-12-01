import type { TrackingTimelineEvent } from "@/types/tracking";

export type TimelineEvent = TrackingTimelineEvent;

function formatMoment(value: string | null): string {
  if (!value) return "";
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return "";
  return date.toLocaleString(undefined, {
    day: "2-digit",
    month: "short",
    year: "numeric",
    hour: "2-digit",
    minute: "2-digit",
  });
}

/**
 * Phase 18 — one chronological timeline shared by public tracking, the
 * customer account and the organisation portals. Entries come from the
 * authoritative business records; the component only presents them.
 */
export default function TrackingTimeline({
  events,
  label = "Progress timeline",
  emptyLabel = "No milestones have been recorded yet.",
}: {
  events: TimelineEvent[];
  label?: string;
  emptyLabel?: string;
}) {
  if (!events.length) {
    return <p className="text-sm text-[var(--color-text-secondary)]">{emptyLabel}</p>;
  }

  const latestIndex = events.length - 1;

  return (
    <ol aria-label={label} className="space-y-3 border-l pl-5" style={{ borderColor: "var(--color-border)" }}>
      {events.map((event, index) => {
        const isCurrent = index === latestIndex;
        return (
          <li key={event.key} className="relative">
            <span
              aria-hidden="true"
              className="absolute -left-[27px] top-1.5 h-3 w-3 rounded-full ring-4"
              style={{
                background: isCurrent ? "var(--color-accent)" : "var(--color-border)",
                // The ring matches the surrounding card so the rail reads as one line.
                ["--tw-ring-color" as string]: "var(--color-surface)",
              }}
            />
            <div className="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-1">
              <p
                className={isCurrent ? "text-sm font-bold" : "text-sm font-semibold"}
                style={{ color: isCurrent ? "var(--color-text)" : "var(--color-text-secondary)" }}
              >
                {event.label}
                {isCurrent ? <span className="sr-only"> (current stage)</span> : null}
              </p>
              {event.at ? (
                <time dateTime={event.at} className="text-xs" style={{ color: "var(--color-text-secondary)" }}>
                  {formatMoment(event.at)}
                </time>
              ) : null}
            </div>
          </li>
        );
      })}
    </ol>
  );
}
