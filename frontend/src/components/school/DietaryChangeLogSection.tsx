import { actionLabels, subjectLabels, type DietaryChangeLogEntry } from "./types";
import { borderStyle, cardClass } from "./ui";

export default function DietaryChangeLogSection({ entries }: { entries: DietaryChangeLogEntry[] }) {
  return (
    <section className={cardClass} style={borderStyle}>
      <div>
        <h2 className="text-lg font-bold text-[var(--color-text)]">Dietary change history</h2>
        <p className="text-xs text-[var(--color-text-secondary)]">
          Every dietary change is recorded with who made it. A change does not alter orders already submitted — contact
          the restaurant if an in-flight order is affected.
        </p>
      </div>

      <ul className="space-y-2">
        {entries.length === 0 && <li className="text-sm text-[var(--color-text-secondary)]">No dietary changes recorded yet.</li>}
        {entries.map((entry) => (
          <li key={entry.id} className="rounded-xl border p-3 text-sm" style={borderStyle}>
            <p className="font-semibold text-[var(--color-text)]">
              {subjectLabels[entry.subject_type] ?? entry.subject_type}
              {entry.subject_label ? ` · ${entry.subject_label}` : ""} — {actionLabels[entry.action] ?? entry.action}
            </p>
            <p className="text-xs text-[var(--color-text-secondary)]">
              {entry.actor ? `By ${entry.actor}` : "By an unknown user"} · {new Date(entry.created_at).toLocaleString()}
            </p>
            {entry.affects_submitted_orders && (
              <p className="mt-1 text-xs font-semibold text-[var(--color-danger)]">
                This change affects an order already submitted.
              </p>
            )}
          </li>
        ))}
      </ul>
    </section>
  );
}
