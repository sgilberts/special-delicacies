import { instructionSourceLabels, type SchoolOrderInstruction } from "./orderTypes";

const safetyClass = "sd-inset border-[var(--color-danger)] bg-[color-mix(in_srgb,var(--color-danger)_10%,var(--color-surface))] p-3";
const advisoryClass = "sd-inset p-3";
const borderStyle = { borderColor: "var(--color-border)" };

function InstructionRow({ instruction, safety }: { instruction: SchoolOrderInstruction; safety: boolean }) {
  const subject = instruction.student_label ?? instruction.subject_label;
  const details = [
    instruction.ingredients_to_avoid ? `Avoid: ${instruction.ingredients_to_avoid}` : null,
    instruction.preparation_instructions ? `Preparation: ${instruction.preparation_instructions}` : null,
    instruction.packaging_instructions ? `Packaging: ${instruction.packaging_instructions}` : null,
    instruction.cross_contact_instructions ? `Cross-contact: ${instruction.cross_contact_instructions}` : null,
    instruction.notes ? `Notes: ${instruction.notes}` : null,
  ].filter(Boolean) as string[];

  return (
    <li className={safety ? safetyClass : advisoryClass} style={safety ? undefined : borderStyle}>
      <div className="flex flex-wrap items-center gap-2 text-xs">
        {safety && (
          <span className="rounded-full bg-[var(--color-danger)] px-2 py-0.5 font-bold uppercase tracking-wide text-white">
            Safety critical
          </span>
        )}
        <span className="font-semibold text-[var(--color-text)]">
          {instruction.allergen ?? instruction.restriction_type ?? "Dietary instruction"}
        </span>
        {subject && <span className="text-[var(--color-text-secondary)]">· {subject}</span>}
        <span className="text-[var(--color-text-secondary)]">
          · {instructionSourceLabels[instruction.source_type] ?? instruction.source_type}
        </span>
      </div>
      {details.length > 0 && (
        <ul className="mt-1 space-y-0.5 text-xs text-[var(--color-text-secondary)]">
          {details.map((detail) => (
            <li key={detail}>{detail}</li>
          ))}
        </ul>
      )}
    </li>
  );
}

export default function OrderDietaryInstructions({ instructions }: { instructions: SchoolOrderInstruction[] }) {
  if (instructions.length === 0) return null;

  const safety = instructions.filter((instruction) => instruction.severity === "safety_critical");
  const advisory = instructions.filter((instruction) => instruction.severity !== "safety_critical");

  return (
    <div className="mt-2 space-y-2">
      {safety.length > 0 && (
        <ul className="space-y-2">
          {safety.map((instruction, index) => (
            <InstructionRow key={`safety-${index}`} instruction={instruction} safety />
          ))}
        </ul>
      )}
      {advisory.length > 0 && (
        <ul className="space-y-2">
          {advisory.map((instruction, index) => (
            <InstructionRow key={`advisory-${index}`} instruction={instruction} safety={false} />
          ))}
        </ul>
      )}
    </div>
  );
}
