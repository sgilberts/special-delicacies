import { useState } from "react";
import { ChevronDown, Clock, MapPin, Sparkles, Users, Utensils } from "lucide-react";
import type { CulinaryDish } from "@/lib/culinary";

function Section({ title, children }: { title: string; children: React.ReactNode }) {
  return (
    <div>
      <h4 className="text-[10px] font-bold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">{title}</h4>
      <div className="mt-1.5 text-sm text-[var(--color-text)]">{children}</div>
    </div>
  );
}

export default function CulinaryRecipeCard({ dish, onAsk }: { dish: CulinaryDish; onAsk: (dish: CulinaryDish) => void }) {
  const [open, setOpen] = useState(false);
  const nutrition = dish.nutrition?.per_serving ?? {};

  return (
    <article className="overflow-hidden rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface)] shadow-[var(--shadow-sm)]">
      <div className="space-y-3 p-4 sm:p-5">
        <div className="flex flex-wrap items-start justify-between gap-2">
          <div className="min-w-0">
            <h3 className="font-display text-base font-extrabold leading-snug text-[var(--color-text)]">{dish.name}</h3>
            <p className="mt-1 flex flex-wrap items-center gap-1.5 text-[11px] font-semibold text-[var(--color-text-secondary)]">
              <span className="inline-flex items-center gap-1">
                <Utensils className="h-3 w-3" aria-hidden="true" /> {dish.cuisine}
              </span>
              {dish.local ? (
                <span className="inline-flex items-center gap-1 rounded-full bg-[var(--accent-bg)] px-2 py-0.5 text-[10px] font-bold uppercase tracking-wide text-[var(--color-accent)]">
                  <MapPin className="h-3 w-3" aria-hidden="true" /> Local
                </span>
              ) : null}
              <span className="inline-flex items-center gap-1">
                <Clock className="h-3 w-3" aria-hidden="true" /> {dish.total_minutes} min
              </span>
              <span className="inline-flex items-center gap-1">
                <Users className="h-3 w-3" aria-hidden="true" /> Serves {dish.servings || "—"}
              </span>
            </p>
          </div>
          <span
            className={`shrink-0 rounded-full px-2.5 py-1 text-[10px] font-bold uppercase tracking-wide ${
              dish.origin === "ai_generated"
                ? "bg-[var(--accent-bg)] text-[var(--color-accent)]"
                : "bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)]"
            }`}
          >
            {dish.origin === "ai_generated" ? "AI draft" : "Offline reference"}
          </span>
        </div>

        <p className="text-sm leading-relaxed text-[var(--color-text-secondary)]">{dish.description}</p>

        {dish.dietary.length > 0 ? (
          <div className="flex flex-wrap gap-1.5">
            {dish.dietary.map((entry) => (
              <span key={entry} className="rounded-full border border-[var(--color-border)] px-2 py-0.5 text-[10px] font-semibold text-[var(--color-text-secondary)]">
                {entry}
              </span>
            ))}
          </div>
        ) : null}

        <div className="flex flex-wrap items-center gap-2">
          <button
            type="button"
            onClick={() => setOpen((value) => !value)}
            aria-expanded={open}
            className="inline-flex items-center gap-1.5 rounded-full border border-[var(--color-border)] px-3 py-1.5 text-xs font-bold text-[var(--color-text)] transition-colors hover:border-[var(--color-accent)] hover:text-[var(--color-accent)]"
          >
            {open ? "Hide recipe" : "View recipe"}
            <ChevronDown className={`h-3.5 w-3.5 transition-transform ${open ? "rotate-180" : ""}`} aria-hidden="true" />
          </button>
          <button
            type="button"
            onClick={() => onAsk(dish)}
            className="inline-flex items-center gap-1.5 rounded-full bg-[var(--color-accent)] px-3 py-1.5 text-xs font-bold text-[var(--color-on-accent)] transition-opacity hover:opacity-90"
          >
            <Sparkles className="h-3.5 w-3.5" aria-hidden="true" /> Ask about this dish
          </button>
        </div>
      </div>

      {open ? (
        <div className="space-y-4 border-t border-[var(--color-border)] bg-[var(--color-surface-secondary)]/40 p-4 sm:p-5">
          <div className="flex items-start gap-2 rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)] p-3 text-[11px] text-[var(--color-text-secondary)]">
            <Sparkles className="mt-0.5 h-3.5 w-3.5 shrink-0 text-[var(--color-accent)]" aria-hidden="true" />
            <span>{dish.approval} {dish.verification}</span>
          </div>

          <Section title="Ingredients">
            <div className="overflow-hidden rounded-xl border border-[var(--color-border)] bg-[var(--color-surface)]">
              <table className="w-full text-sm">
                <tbody>
                  {dish.ingredients.map((ingredient, index) => (
                    <tr key={`${ingredient.item}-${index}`} className="border-b border-[var(--color-border)] last:border-0">
                      <td className="px-3 py-2 text-[var(--color-text)]">{ingredient.item}</td>
                      <td className="px-3 py-2 text-right font-semibold text-[var(--color-text-secondary)]">{ingredient.quantity}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </Section>

          <Section title="Method">
            <ol className="list-decimal space-y-1.5 pl-5">
              {dish.steps.map((step, index) => (
                <li key={index} className="leading-relaxed">{step}</li>
              ))}
            </ol>
          </Section>

          {dish.equipment.length > 0 ? (
            <Section title="Equipment">
              <p>{dish.equipment.join(" · ")}</p>
            </Section>
          ) : null}

          {dish.plating ? (
            <Section title="Plating and accompaniments">
              <p>{dish.plating}</p>
              {dish.accompaniments.length > 0 ? <p className="mt-1 text-[var(--color-text-secondary)]">Serve with: {dish.accompaniments.join(", ")}.</p> : null}
            </Section>
          ) : null}

          {dish.storage ? (
            <Section title="Storage">
              <p>{dish.storage}</p>
            </Section>
          ) : null}

          <Section title="Allergens">
            <p>{dish.allergens.length > 0 ? dish.allergens.join(", ") : "No major allergen declared in the base recipe."}</p>
            {dish.allergen_note ? <p className="mt-1 text-[var(--color-text-secondary)]">{dish.allergen_note}</p> : null}
          </Section>

          {Object.keys(nutrition).length > 0 ? (
            <Section title="Estimated nutrition (per serving)">
              <div className="flex flex-wrap gap-2">
                {Object.entries(nutrition).map(([key, value]) => (
                  <span key={key} className="rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] px-2.5 py-1 text-xs">
                    <span className="text-[var(--color-text-secondary)]">{key.replace(/_/g, " ")}: </span>
                    <span className="font-semibold">{value}</span>
                  </span>
                ))}
              </div>
              {dish.nutrition?.note ? <p className="mt-1.5 text-[11px] text-[var(--color-text-secondary)]">{dish.nutrition.note}</p> : null}
            </Section>
          ) : null}

          {dish.variations.length > 0 ? (
            <Section title="Possible variations">
              <ul className="list-disc space-y-1 pl-5">
                {dish.variations.map((variation, index) => (
                  <li key={index}>{variation}</li>
                ))}
              </ul>
            </Section>
          ) : null}

          {dish.substitutions.length > 0 ? (
            <Section title="Substitutions">
              <ul className="space-y-1.5">
                {dish.substitutions.map((entry, index) => (
                  <li key={index}>
                    <span className="font-semibold">{entry.ingredient}</span> → {entry.alternatives.join(", ")}.
                    {entry.note ? <span className="text-[var(--color-text-secondary)]"> {entry.note}</span> : null}
                  </li>
                ))}
              </ul>
            </Section>
          ) : null}

          <Section title="References">
            <ul className="space-y-1 text-xs text-[var(--color-text-secondary)]">
              {dish.sources.map((source, index) => (
                <li key={index}>{source.label}</li>
              ))}
            </ul>
          </Section>
        </div>
      ) : null}
    </article>
  );
}
