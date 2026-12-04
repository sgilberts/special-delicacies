import { Eye, ImageOff, Users } from "lucide-react";

export interface ResourceItem {
  id: number;
  name: string;
  description?: string | null;
  capacity: number;
  image_url?: string | null;
  meta?: string | null;
  unavailable?: boolean;
}

interface Props {
  items: ResourceItem[];
  selected: number[];
  onToggle: (id: number) => void;
  onPreview?: (item: ResourceItem) => void;
  emptyMessage: string;
}

/** Multi-select cards for tables and seating areas. */
export default function ResourcePicker({ items, selected, onToggle, onPreview, emptyMessage }: Props) {
  if (items.length === 0) {
    return (
      <p className="rounded-2xl border border-dashed border-[var(--color-border)] p-6 text-center text-sm text-[var(--color-text-secondary)]">
        {emptyMessage}
      </p>
    );
  }

  return (
    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2 xl:grid-cols-3">
      {items.map((item) => {
        const isSelected = selected.includes(item.id);
        return (
          <div
            key={item.id}
            className={`group relative overflow-hidden rounded-2xl border transition-all ${
              isSelected
                ? "border-[var(--color-accent)] bg-[var(--accent-bg)] shadow-sm"
                : "border-[var(--color-border)] bg-[var(--color-surface)] hover:border-[var(--color-accent)]/50"
            } ${item.unavailable ? "opacity-60" : ""}`}
          >
            <button
              type="button"
              role="checkbox"
              aria-checked={isSelected}
              aria-label={`${isSelected ? "Deselect" : "Select"} ${item.name}`}
              disabled={item.unavailable}
              onClick={() => onToggle(item.id)}
              className="flex w-full items-start gap-3 p-3 text-left disabled:cursor-not-allowed"
            >
              <span className="grid h-16 w-16 shrink-0 place-items-center overflow-hidden rounded-xl bg-[var(--color-surface-secondary)]">
                {item.image_url ? (
                  <img src={item.image_url} alt="" className="h-full w-full object-cover" loading="lazy" />
                ) : (
                  <ImageOff size={20} className="text-[var(--color-text-secondary)]" aria-hidden="true" />
                )}
              </span>
              <span className="min-w-0 flex-1">
                <span className="flex items-start justify-between gap-2">
                  <span className="block truncate font-display text-sm font-extrabold text-[var(--color-text)]">{item.name}</span>
                  <span
                    aria-hidden="true"
                    className={`mt-0.5 grid h-5 w-5 shrink-0 place-items-center rounded-md border text-[11px] font-black ${
                      isSelected
                        ? "border-[var(--color-accent)] bg-[var(--color-accent)] text-[var(--color-on-accent)]"
                        : "border-[var(--color-border)] bg-[var(--color-surface)]"
                    }`}
                  >
                    {isSelected ? "✓" : ""}
                  </span>
                </span>
                <span className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs text-[var(--color-text-secondary)]">
                  <span className="inline-flex items-center gap-1 font-semibold">
                    <Users size={12} aria-hidden="true" /> {item.capacity > 0 ? `${item.capacity} guests` : "Capacity on request"}
                  </span>
                  {item.meta && <span className="truncate">{item.meta}</span>}
                </span>
                {item.description && (
                  <span className="mt-1 line-clamp-2 block text-xs leading-relaxed text-[var(--color-text-secondary)]">{item.description}</span>
                )}
                {item.unavailable && (
                  <span className="mt-1 block text-[11px] font-bold uppercase tracking-wider text-[var(--color-danger)]">
                    Unavailable for the selected time
                  </span>
                )}
              </span>
            </button>

            {onPreview && (
              <button
                type="button"
                onClick={() => onPreview(item)}
                className="absolute bottom-2 right-2 inline-flex items-center gap-1 rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] px-2 py-1 text-[11px] font-bold text-[var(--color-text-secondary)] hover:border-[var(--color-accent)] hover:text-[var(--color-text)]"
                aria-label={`Preview ${item.name}`}
              >
                <Eye size={12} aria-hidden="true" /> Preview
              </button>
            )}
          </div>
        );
      })}
    </div>
  );
}
