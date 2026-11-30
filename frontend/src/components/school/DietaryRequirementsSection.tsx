import { useState } from "react";
import {
  allergenLabels,
  requirementTypeLabels,
  restrictionTypeLabels,
  SAFETY_STATEMENT,
  severityLabels,
  type SchoolRequirement,
  type Student,
  type StudentRequirement,
} from "./types";
import { borderStyle, cardClass, inputClass, labelClass, primaryButtonClass, secondaryButtonClass, textareaClass } from "./ui";

export default function DietaryRequirementsSection({
  requirements,
  students,
  studentRequirements,
  editable,
  onAddRequirement,
  onDeactivateRequirement,
  onAddStudentRequirement,
  onDeactivateStudentRequirement,
}: {
  requirements: SchoolRequirement[];
  students: Student[];
  studentRequirements: StudentRequirement[];
  editable: boolean;
  onAddRequirement: (values: Record<string, unknown>) => void;
  onDeactivateRequirement: (id: number) => void;
  onAddStudentRequirement: (studentId: number, values: Record<string, unknown>) => void;
  onDeactivateStudentRequirement: (studentId: number, requirementId: number) => void;
}) {
  const activeStudents = students.filter((student) => student.is_active);
  const safetyCritical = studentRequirements.filter((row) => row.is_active && row.is_safety_critical);
  const advisory = studentRequirements.filter((row) => row.is_active && !row.is_safety_critical);
  const inactive = studentRequirements.filter((row) => !row.is_active);

  return (
    <>
      <section className={cardClass} style={borderStyle}>
        <div>
          <h2 className="text-lg font-bold text-[var(--color-text)]">School-wide dietary requirements</h2>
          <p className="text-xs text-[var(--color-text-secondary)]">
            Rules that apply to the whole school — no student record required.
          </p>
        </div>

        <ul className="space-y-2">
          {requirements.length === 0 && <li className="text-sm text-[var(--color-text-secondary)]">No school-wide requirements recorded yet.</li>}
          {requirements.map((requirement) => (
            <li key={requirement.id} className="flex flex-wrap items-start justify-between gap-2 rounded-xl border p-3 text-sm" style={borderStyle}>
              <div>
                <p className="font-semibold text-[var(--color-text)]">
                  {requirementTypeLabels[requirement.requirement_type] ?? requirement.requirement_type}: {requirement.description}
                  {!requirement.is_active && <span className="ml-2 text-xs font-semibold text-[var(--color-danger)]">Inactive</span>}
                </p>
                {requirement.instructions && <p className="mt-1 text-xs text-[var(--color-text-secondary)]">{requirement.instructions}</p>}
                {requirement.effective_from && (
                  <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Effective from {requirement.effective_from}</p>
                )}
              </div>
              {editable && requirement.is_active && (
                <button type="button" onClick={() => onDeactivateRequirement(requirement.id)} className={secondaryButtonClass} style={borderStyle}>
                  Deactivate
                </button>
              )}
            </li>
          ))}
        </ul>

        {editable && <SchoolRequirementForm onAdd={onAddRequirement} />}
      </section>

      <section className={cardClass} style={borderStyle}>
        <div>
          <h2 className="text-lg font-bold text-[var(--color-text)]">Individual dietary and allergy records</h2>
          <p className="text-xs text-[var(--color-text-secondary)]">{SAFETY_STATEMENT}</p>
        </div>

        {safetyCritical.length > 0 && (
          <div className="space-y-2 rounded-xl border-2 p-4" style={{ borderColor: "var(--color-danger)" }}>
            <h3 className="text-sm font-bold uppercase tracking-wide text-[var(--color-danger)]">Safety-critical allergy warnings</h3>
            {safetyCritical.map((row) => (
              <div key={row.id} className="rounded-lg bg-[var(--color-danger)]/5 p-3 text-sm">
                <p className="font-semibold text-[var(--color-text)]">
                  {row.student_label ?? "Student"} — {restrictionTypeLabels[row.restriction_type] ?? row.restriction_type}
                  {row.allergen ? `: ${allergenLabels[row.allergen] ?? row.allergen}` : ""}
                </p>
                <dl className="mt-1 grid gap-1 text-xs text-[var(--color-text-secondary)] sm:grid-cols-2">
                  {row.ingredients_to_avoid && <div><dt className="font-semibold">Avoid</dt><dd>{row.ingredients_to_avoid}</dd></div>}
                  {row.preparation_instructions && <div><dt className="font-semibold">Separate preparation</dt><dd>{row.preparation_instructions}</dd></div>}
                  {row.packaging_instructions && <div><dt className="font-semibold">Separate packaging</dt><dd>{row.packaging_instructions}</dd></div>}
                  {row.cross_contact_instructions && <div><dt className="font-semibold">Cross-contact prevention</dt><dd>{row.cross_contact_instructions}</dd></div>}
                </dl>
                {editable && (
                  <button type="button" onClick={() => onDeactivateStudentRequirement(row.student_id, row.id)} className={`${secondaryButtonClass} mt-2`} style={borderStyle}>
                    Deactivate
                  </button>
                )}
              </div>
            ))}
          </div>
        )}

        <ul className="space-y-2">
          {advisory.length === 0 && safetyCritical.length === 0 && (
            <li className="text-sm text-[var(--color-text-secondary)]">No individual dietary records yet.</li>
          )}
          {advisory.map((row) => (
            <li key={row.id} className="flex flex-wrap items-start justify-between gap-2 rounded-xl border p-3 text-sm" style={borderStyle}>
              <div>
                <p className="font-semibold text-[var(--color-text)]">
                  {row.student_label ?? "Student"} — {restrictionTypeLabels[row.restriction_type] ?? row.restriction_type}
                  {row.allergen ? `: ${allergenLabels[row.allergen] ?? row.allergen}` : ""}
                </p>
                <p className="text-xs text-[var(--color-text-secondary)]">
                  {[row.ingredients_to_avoid, row.preparation_instructions, row.notes].filter(Boolean).join(" · ") || "No further instructions"}
                </p>
              </div>
              {editable && (
                <button type="button" onClick={() => onDeactivateStudentRequirement(row.student_id, row.id)} className={secondaryButtonClass} style={borderStyle}>
                  Deactivate
                </button>
              )}
            </li>
          ))}
          {inactive.map((row) => (
            <li key={row.id} className="rounded-xl border p-3 text-sm opacity-60" style={borderStyle}>
              {row.student_label ?? "Student"} — {restrictionTypeLabels[row.restriction_type] ?? row.restriction_type}
              <span className="ml-2 text-xs font-semibold text-[var(--color-danger)]">Inactive</span>
            </li>
          ))}
        </ul>

        {editable && activeStudents.length > 0 && <StudentRequirementForm students={activeStudents} onAdd={onAddStudentRequirement} />}
        {editable && activeStudents.length === 0 && (
          <p className="text-sm text-[var(--color-text-secondary)]">Add a student record first to attach an individual dietary record.</p>
        )}
      </section>
    </>
  );
}

function SchoolRequirementForm({ onAdd }: { onAdd: (values: Record<string, unknown>) => void }) {
  const [form, setForm] = useState({ requirement_type: "vegetarian", description: "", instructions: "", effective_from: "" });

  return (
    <form
      className="grid gap-3 sm:grid-cols-2"
      onSubmit={(event) => {
        event.preventDefault();
        onAdd({ ...form, instructions: form.instructions || null, effective_from: form.effective_from || null });
        setForm({ requirement_type: "vegetarian", description: "", instructions: "", effective_from: "" });
      }}
    >
      <label className={labelClass}>Type
        <select className={inputClass} style={borderStyle} value={form.requirement_type} onChange={(e) => setForm({ ...form, requirement_type: e.target.value })}>
          {Object.entries(requirementTypeLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
        </select>
      </label>
      <label className={labelClass}>Description
        <input className={inputClass} style={borderStyle} value={form.description} onChange={(e) => setForm({ ...form, description: e.target.value })} placeholder="Vegetarian option for 60 pupils" required />
      </label>
      <label className={labelClass}>Effective from
        <input type="date" className={inputClass} style={borderStyle} value={form.effective_from} onChange={(e) => setForm({ ...form, effective_from: e.target.value })} />
      </label>
      <label className={`${labelClass} sm:col-span-2`}>Instructions
        <textarea className={textareaClass} style={borderStyle} rows={2} value={form.instructions} onChange={(e) => setForm({ ...form, instructions: e.target.value })} />
      </label>
      <div className="sm:col-span-2">
        <button type="submit" className={primaryButtonClass}>Add school-wide requirement</button>
      </div>
    </form>
  );
}

function StudentRequirementForm({ students, onAdd }: {
  students: Student[];
  onAdd: (studentId: number, values: Record<string, unknown>) => void;
}) {
  const [form, setForm] = useState({
    student_id: String(students[0]?.id ?? ""),
    restriction_type: "allergy",
    allergen: "",
    severity: "safety_critical",
    ingredients_to_avoid: "",
    preparation_instructions: "",
    packaging_instructions: "",
    cross_contact_instructions: "",
    notes: "",
  });

  const isAllergy = form.restriction_type === "allergy";

  return (
    <form
      className="grid gap-3 sm:grid-cols-2"
      onSubmit={(event) => {
        event.preventDefault();
        if (!form.student_id) return;
        onAdd(Number(form.student_id), {
          restriction_type: form.restriction_type,
          allergen: isAllergy && form.allergen ? form.allergen : null,
          severity: form.severity,
          ingredients_to_avoid: form.ingredients_to_avoid || null,
          preparation_instructions: form.preparation_instructions || null,
          packaging_instructions: form.packaging_instructions || null,
          cross_contact_instructions: form.cross_contact_instructions || null,
          notes: form.notes || null,
        });
        setForm({ ...form, allergen: "", ingredients_to_avoid: "", preparation_instructions: "", packaging_instructions: "", cross_contact_instructions: "", notes: "" });
      }}
    >
      <label className={labelClass}>Student
        <select className={inputClass} style={borderStyle} value={form.student_id} onChange={(e) => setForm({ ...form, student_id: e.target.value })} required>
          {students.map((student) => <option key={student.id} value={student.id}>{student.display_label}</option>)}
        </select>
      </label>
      <label className={labelClass}>Restriction type
        <select className={inputClass} style={borderStyle} value={form.restriction_type} onChange={(e) => setForm({ ...form, restriction_type: e.target.value })}>
          {Object.entries(restrictionTypeLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
        </select>
      </label>
      <label className={labelClass}>Severity
        <select className={inputClass} style={borderStyle} value={form.severity} onChange={(e) => setForm({ ...form, severity: e.target.value })}>
          {Object.entries(severityLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
        </select>
      </label>
      {isAllergy && (
        <label className={labelClass}>Allergen
          <select className={inputClass} style={borderStyle} value={form.allergen} onChange={(e) => setForm({ ...form, allergen: e.target.value })} required>
            <option value="">Select allergen</option>
            {Object.entries(allergenLabels).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
          </select>
        </label>
      )}
      <label className={labelClass}>Ingredients to avoid
        <input className={inputClass} style={borderStyle} value={form.ingredients_to_avoid} onChange={(e) => setForm({ ...form, ingredients_to_avoid: e.target.value })} />
      </label>
      <label className={labelClass}>Separate preparation
        <input className={inputClass} style={borderStyle} value={form.preparation_instructions} onChange={(e) => setForm({ ...form, preparation_instructions: e.target.value })} />
      </label>
      <label className={labelClass}>Separate packaging
        <input className={inputClass} style={borderStyle} value={form.packaging_instructions} onChange={(e) => setForm({ ...form, packaging_instructions: e.target.value })} />
      </label>
      <label className={labelClass}>Cross-contact prevention
        <input className={inputClass} style={borderStyle} value={form.cross_contact_instructions} onChange={(e) => setForm({ ...form, cross_contact_instructions: e.target.value })} />
      </label>
      <label className={`${labelClass} sm:col-span-2`}>Notes
        <textarea className={textareaClass} style={borderStyle} rows={2} value={form.notes} onChange={(e) => setForm({ ...form, notes: e.target.value })} />
      </label>
      <div className="sm:col-span-2">
        <button type="submit" className={primaryButtonClass}>Add dietary record</button>
      </div>
    </form>
  );
}
