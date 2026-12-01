import { useState } from "react";
import type { MealGroup } from "./types";
import { borderStyle, cardClass, inputClass, labelClass, primaryButtonClass, secondaryButtonClass } from "./ui";

export default function MealGroupsSection({ groups, editable, onAdd, onDeactivate }: {
  groups: MealGroup[];
  editable: boolean;
  onAdd: (values: Record<string, unknown>) => void;
  onDeactivate: (id: number) => void;
}) {
  const [form, setForm] = useState({ label: "", grade_level: "", headcount: "", dietary_summary: "" });

  return (
    <section className={cardClass} style={borderStyle}>
      <div>
        <h2 className="text-lg font-bold text-[var(--color-text)]">Meal groups</h2>
        <p className="text-xs text-[var(--color-text-secondary)]">
          A class or grade with a headcount. No named children are needed here.
        </p>
      </div>

      <ul className="space-y-2">
        {groups.length === 0 && <li className="text-sm text-[var(--color-text-secondary)]">No meal groups recorded yet.</li>}
        {groups.map((group) => (
          <li key={group.id} className="flex flex-wrap items-center justify-between gap-2 rounded-xl border p-3 text-sm" style={borderStyle}>
            <div>
              <p className="font-semibold text-[var(--color-text)]">
                {group.label}
                {!group.is_active && <span className="ml-2 text-xs font-semibold text-[var(--color-danger)]">Inactive</span>}
              </p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {[group.grade_level, group.headcount !== null ? `${group.headcount} pupils` : null].filter(Boolean).join(" · ") || "No grade or headcount"}
              </p>
              {group.dietary_summary && <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{group.dietary_summary}</p>}
            </div>
            {editable && group.is_active && (
              <button type="button" onClick={() => onDeactivate(group.id)} className={secondaryButtonClass} style={borderStyle}>
                Deactivate
              </button>
            )}
          </li>
        ))}
      </ul>

      {editable && (
        <form
          className="grid gap-3 sm:grid-cols-2"
          onSubmit={(event) => {
            event.preventDefault();
            onAdd({ ...form, headcount: form.headcount === "" ? null : Number(form.headcount) });
            setForm({ label: "", grade_level: "", headcount: "", dietary_summary: "" });
          }}
        >
          <label className={labelClass}>Label
            <input className={inputClass} style={borderStyle} value={form.label} onChange={(e) => setForm({ ...form, label: e.target.value })} required />
          </label>
          <label className={labelClass}>Grade level
            <input className={inputClass} style={borderStyle} value={form.grade_level} onChange={(e) => setForm({ ...form, grade_level: e.target.value })} />
          </label>
          <label className={labelClass}>Headcount
            <input type="number" min={0} className={inputClass} style={borderStyle} value={form.headcount} onChange={(e) => setForm({ ...form, headcount: e.target.value })} />
          </label>
          <label className={labelClass}>Group dietary summary
            <input className={inputClass} style={borderStyle} value={form.dietary_summary} onChange={(e) => setForm({ ...form, dietary_summary: e.target.value })} />
          </label>
          <div className="sm:col-span-2">
            <button type="submit" className={primaryButtonClass}>Add meal group</button>
          </div>
        </form>
      )}
    </section>
  );
}
