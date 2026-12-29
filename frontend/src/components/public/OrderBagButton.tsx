import { ShoppingBag } from "lucide-react";

interface OrderBagButtonProps {
  itemCount: number;
  onClick: () => void;
  /** Desktop shows the label beside the icon; the phone header stays icon-only. */
  withLabel?: boolean;
}

/**
 * Header entry point to the order bag. It mirrors the header's other round
 * controls and carries a live count so the bag is never a mystery.
 */
export default function OrderBagButton({ itemCount, onClick, withLabel = false }: OrderBagButtonProps) {
  return (
    <button
      type="button"
      onClick={onClick}
      aria-label={itemCount > 0 ? `Open order bag, ${itemCount} ${itemCount === 1 ? "item" : "items"}` : "Open order bag"}
      aria-haspopup="dialog"
      className={`relative inline-flex min-h-10 items-center justify-center rounded-full border transition-colors hover:border-[var(--color-accent)] focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 ${
        withLabel ? "gap-2 px-2.5 2xl:px-3.5 text-sm font-semibold" : "w-10"
      }`}
      style={{
        color: "var(--color-text)",
        background: "var(--color-surface-secondary)",
        borderColor: "var(--color-border)",
        outlineColor: "var(--color-accent)",
      }}
    >
      <ShoppingBag size={18} strokeWidth={2} aria-hidden="true" />
      {withLabel && <span className="hidden 2xl:inline">Bag</span>}
      {itemCount > 0 && (
        <span
          aria-hidden="true"
          className="tabular-nums absolute -right-1 -top-1 inline-flex h-5 min-w-5 items-center justify-center rounded-full px-1 text-[10px] font-extrabold text-white shadow-sm"
          style={{ background: "var(--gradient-sunset-spice)" }}
        >
          {itemCount > 9 ? "9+" : itemCount}
        </span>
      )}
    </button>
  );
}
