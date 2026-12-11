import { useState } from "react";
import { Check, Eye, ImageOff, Images, Users } from "lucide-react";
import { MotionCard } from "@/components/ui/MotionPrimitives";

export interface SelectableResource {
  id: number;
  name: string;
  description?: string | null;
  capacity: number;
  imageUrl?: string | null;
  galleryImages?: string[];
  available?: boolean;
  meta?: string | null;
}

/**
 * Multi-select grid for tables and seating areas. Selection state is owned by
 * the caller so the combined capacity can be validated before submission.
 */
export default function SelectionGrid({
  items,
  selected,
  onToggle,
  onPreview,
  emptyMessage,
  unavailableLabel = "Unavailable for this time",
  mediaFallbackLabel,
}: {
  items: SelectableResource[];
  selected: number[];
  onToggle: (id: number) => void;
  onPreview?: (item: SelectableResource) => void;
  emptyMessage: string;
  unavailableLabel?: string;
  /** Shown instead of the image when a resource has none or it fails to load. */
  mediaFallbackLabel?: string;
}) {
  const [failedImages, setFailedImages] = useState<number[]>([]);

  if (items.length === 0) {
    return (
      <p className="rounded-2xl border border-dashed border-[var(--color-border)] p-6 text-center text-sm text-[var(--color-text-secondary)]">
        {emptyMessage}
      </p>
    );
  }

  return (
    <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
      {items.map((item) => {
        const isSelected = selected.includes(item.id);
        const unavailable = item.available === false;
        const primaryUrl = item.imageUrl ?? item.galleryImages?.[0] ?? null;
        const photoCount = item.galleryImages?.length ?? (primaryUrl ? 1 : 0);
        return (
          <MotionCard key={item.id}>
            <div
              className={`overflow-hidden rounded-2xl border transition-all h-full ${
                isSelected
                  ? "border-[var(--color-accent)] bg-[var(--accent-bg)] shadow-sm"
                  : "border-[var(--color-border)] bg-[var(--color-surface)]"
              } ${unavailable ? "opacity-60" : ""}`}
            >
              {primaryUrl && !failedImages.includes(item.id) ? (
                <div className="relative h-32 w-full overflow-hidden">
                  <img
                    src={primaryUrl}
                    alt={item.name}
                    className="h-full w-full object-cover"
                    loading="lazy"
                    decoding="async"
                    onError={() => setFailedImages((current) => (current.includes(item.id) ? current : [...current, item.id]))}
                  />
                  {photoCount > 1 && (
                    <span className="sd-glass-chip absolute right-2 bottom-2 inline-flex items-center gap-1 rounded-full px-2 py-0.5 text-[10px] font-bold text-[var(--color-text)]">
                      <Images size={11} /> {photoCount} photos
                    </span>
                  )}
                </div>
              ) : mediaFallbackLabel ? (
                <div className="flex h-32 w-full items-center justify-center gap-1.5 bg-[var(--color-surface-secondary)] text-[var(--color-text-secondary)]">
                  <ImageOff size={14} />
                  <span className="text-[11px] font-semibold uppercase tracking-wider">{mediaFallbackLabel}</span>
                </div>
              ) : null}
              <div className="space-y-2 p-4">
                <div className="flex items-start justify-between gap-2">
                  <div>
                    <p className="font-display text-sm font-extrabold text-[var(--color-text)]">{item.name}</p>
                    {item.meta && <p className="text-[11px] font-semibold uppercase tracking-wider text-[var(--color-text-secondary)]">{item.meta}</p>}
                  </div>
                  <span className="inline-flex shrink-0 items-center gap-1 rounded-full border border-[var(--color-border)] px-2 py-0.5 text-[11px] font-bold tabular-nums text-[var(--color-text)]">
                    <Users size={11} /> {item.capacity}
                  </span>
                </div>
                {item.description && (
                  <p className="line-clamp-2 text-xs leading-relaxed text-[var(--color-text-secondary)]">{item.description}</p>
                )}
                {unavailable && (
                  <p className="text-[11px] font-bold uppercase tracking-wider text-rose-600 dark:text-rose-400">{unavailableLabel}</p>
                )}
                <div className="flex flex-wrap items-center gap-2 pt-1">
                  <button
                    type="button"
                    aria-pressed={isSelected}
                    disabled={unavailable}
                    onClick={() => onToggle(item.id)}
                    className={`inline-flex items-center gap-1.5 rounded-xl px-3 py-1.5 text-xs font-bold transition-colors ${
                      isSelected
                        ? "bg-[var(--color-accent)] text-[var(--color-on-accent)]"
                        : "border border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-text)] hover:border-[var(--color-accent)]"
                    } disabled:cursor-not-allowed disabled:opacity-50`}
                  >
                    <Check size={13} /> {isSelected ? "Selected" : "Select"}
                  </button>
                  {onPreview && (
                    <button
                      type="button"
                      onClick={() => onPreview(item)}
                      className="inline-flex items-center gap-1.5 rounded-xl px-2.5 py-1.5 text-xs font-bold text-[var(--color-accent)] hover:underline"
                    >
                      <Eye size={13} /> View details
                    </button>
                  )}
                </div>
              </div>
            </div>
          </MotionCard>
        );
      })}
    </div>
  );
}
