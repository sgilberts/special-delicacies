import { useState } from "react";
import type { MealGroup, Student } from "./types";
import { borderStyle, cardClass, inputClass, labelClass, primaryButtonClass, secondaryButtonClass } from "./ui";

export default function StudentsSection({ students, groups, editable, onAdd, onDeactivate }: {
  students: Student[];
  groups: MealGroup[];
  editable: boolean;
  onAdd: (values: Record<string, unknown>) => void;
  onDeactivate: (id: number) => void;
}) {
  const [form, setForm] = useState({ display_label: "", school_reference: "", grade_level: "", meal_group_id: "" });
  const activeGroups = groups.filter((group) => group.is_active);

  return (
    <section className={cardClass} style={borderStyle}>
      <div>
        <h2 className="text-lg font-bold text-[var(--color-text)]">Student records</h2>
        <p className="text-xs text-[var(--color-text-secondary)]">
          Only where individual dietary tracking is needed. Use initials or first name + class — never a full legal name,
          and never contact details.
        </p>
      </div>

      <ul className="space-y-2">
        {students.length === 0 && <li className="text-sm text-[var(--color-text-secondary)]">No student records yet.</li>}
        {students.map((student) => (
          <li key={student.id} className="flex flex-wrap items-center justify-between gap-2 rounded-xl border p-3 text-sm" style={borderStyle}>
            <div>
              <p className="font-semibold text-[var(--color-text)]">
                {student.display_label}
                {!student.is_active && <span className="ml-2 text-xs font-semibold text-[var(--color-danger)]">Inactive</span>}
                {student.safety_critical_count > 0 && (
                  <span className="ml-2 rounded-full bg-[var(--color-danger)]/10 px-2 py-0.5 text-xs font-semibold text-[var(--color-danger)]">
                    {student.safety_critical_count} safety-critical
                  </span>
                )}
              </p>
              <p className="text-xs text-[var(--color-text-secondary)]">
                {[student.school_reference, student.meal_group ?? "No meal group", student.grade_level].filter(Boolean).join(" · ")}
                {student.active_dietary_count > 0 ? ` · ${student.active_dietary_count} dietary record${student.active_dietary_count === 1 ? "" : "s"}` : ""}
              </p>
            </div>
            {editable && student.is_active && (
              <button type="button" onClick={() => onDeactivate(student.id)} className={secondaryButtonClass} style={borderStyle}>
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
            onAdd({
              display_label: form.display_label,
              school_reference: form.school_reference || null,
              grade_level: form.grade_level || null,
              meal_group_id: form.meal_group_id === "" ? null : Number(form.meal_group_id),
            });
            setForm({ display_label: "", school_reference: "", grade_level: "", meal_group_id: "" });
          }}
        >
          <label className={labelClass}>Display label
            <input className={inputClass} style={borderStyle} value={form.display_label} onChange={(e) => setForm({ ...form, display_label: e.target.value })} placeholder="A.K. — JHS 1" required />
          </label>
          <label className={labelClass}>School reference
            <input className={inputClass} style={borderStyle} value={form.school_reference} onChange={(e) => setForm({ ...form, school_reference: e.target.value })} />
          </label>
          <label className={labelClass}>Grade level
            <input className={inputClass} style={borderStyle} value={form.grade_level} onChange={(e) => setForm({ ...form, grade_level: e.target.value })} />
          </label>
          <label className={labelClass}>Meal group
            <select className={inputClass} style={borderStyle} value={form.meal_group_id} onChange={(e) => setForm({ ...form, meal_group_id: e.target.value })}>
              <option value="">No meal group</option>
              {activeGroups.map((group) => <option key={group.id} value={group.id}>{group.label}</option>)}
            </select>
          </label>
          <div className="sm:col-span-2">
            <button type="submit" className={primaryButtonClass}>Add student record</button>
          </div>
        </form>
      )}
    </section>
  );
}
