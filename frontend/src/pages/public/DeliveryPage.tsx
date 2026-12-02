import { useEffect, useState, useCallback, useMemo } from "react";
import { Link, useNavigate } from "react-router-dom";
import {
  ShoppingCart,
  Search,
  Plus,
  Minus,
  X,
  Trash2,
  Bike,
  ChevronRight,
  UtensilsCrossed,
} from "lucide-react";
import { cachedGet } from "@/lib/api";
import { assetUrl } from "@/lib/assetUrl";
import { useRestaurantContent } from "@/hooks/useRestaurantContent";
import type { ApiResponse, MenuCategory, MenuItem, DeliveryZone } from "@/types/api";
import LoadingSpinner from "@/components/public/LoadingSpinner";
import ThemeToggle from "@/components/public/ThemeToggle";
import PageHeader from "@/components/public/PageHeader";
import EmptyState from "@/components/public/EmptyState";
import ErrorState from "@/components/public/ErrorState";

// ─── Types ───────────────────────────────────────────────────────────────────

export interface CartEntry {
  menu_item_id: number;
  item: MenuItem;
  quantity: number;
  special_instructions: string;
}

type CartState = Record<number, CartEntry>;

// ─── Helpers ─────────────────────────────────────────────────────────────────

function formatPrice(price: string): string {
  const val = parseFloat(price);
  return isNaN(val) ? `GH₵ ${price}` : `GH₵ ${val.toFixed(2)}`;
}

function formatCurrency(val: number): string {
  return `GH₵ ${val.toFixed(2)}`;
}

function cartToArray(cart: CartState): CartEntry[] {
  return Object.values(cart);
}

function cartTotal(cart: CartState): number {
  return cartToArray(cart).reduce(
    (sum, e) => sum + parseFloat(e.item.price) * e.quantity,
    0
  );
}

function cartItemCount(cart: CartState): number {
  return cartToArray(cart).reduce((sum, e) => sum + e.quantity, 0);
}

function saveCartToSession(cart: CartState) {
  try {
    sessionStorage.setItem("delivery_cart", JSON.stringify(cartToArray(cart)));
  } catch {
    // ignore
  }
}

function saveZonesToSession(zones: DeliveryZone[]) {
  try {
    sessionStorage.setItem("delivery_zones", JSON.stringify(zones));
  } catch {
    // ignore
  }
}

/** 44px round stepper control used by the menu cards and the order bag. */
const stepperButton =
  "grid h-11 w-11 shrink-0 place-items-center rounded-full border border-[var(--color-border)] bg-[var(--color-surface)] text-[var(--color-text)] transition-colors hover:border-[var(--color-accent)] hover:text-[var(--color-accent)] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[var(--color-accent)]";

// ─── Sub-components ──────────────────────────────────────────────────────────

function MenuItemCard({
  item,
  quantity,
  onAdd,
  onRemove,
}: {
  item: MenuItem;
  quantity: number;
  onAdd: (item: MenuItem) => void;
  onRemove: (itemId: number) => void;
}) {
  const imageUrl = assetUrl(item.image_url || item.image_path);

  return (
    <article className="sd-card flex flex-col transition-shadow duration-200 hover:shadow-[var(--shadow-md)]">
      <div className="relative flex aspect-[4/3] w-full items-center justify-center overflow-hidden bg-[var(--color-surface-secondary)]">
        {imageUrl ? (
          <img
            src={imageUrl}
            alt={item.name}
            loading="lazy"
            className="h-full w-full object-cover"
            onError={(e) => {
              (e.currentTarget as HTMLImageElement).style.display = "none";
            }}
          />
        ) : (
          <UtensilsCrossed
            size={34}
            strokeWidth={1.5}
            className="text-[var(--color-text-secondary)]"
            aria-hidden="true"
          />
        )}
      </div>

      <div className="flex flex-1 flex-col gap-3 p-4">
        <div className="flex-1">
          <h3 className="sd-headline-sm text-[var(--color-text)]">{item.name}</h3>
          {item.description && (
            <p className="sd-body mt-1 line-clamp-2 text-[var(--color-text-secondary)]">
              {item.description}
            </p>
          )}
        </div>

        <div className="flex items-center justify-between gap-3">
          <span className="sd-label-lg font-bold text-[var(--color-accent)]">
            {formatPrice(item.price)}
          </span>

          {quantity === 0 ? (
            <button
              type="button"
              onClick={() => onAdd(item)}
              className="sd-btn sd-btn--primary sd-btn--sm"
            >
              <Plus size={15} aria-hidden="true" />
              Add
            </button>
          ) : (
            <div className="flex items-center gap-2">
              <button
                type="button"
                onClick={() => onRemove(item.id)}
                className={stepperButton}
                aria-label={`Decrease ${item.name} quantity`}
              >
                <Minus size={16} aria-hidden="true" />
              </button>
              <span
                className="w-6 text-center text-sm font-bold text-[var(--color-text)]"
                aria-live="polite"
              >
                {quantity}
              </span>
              <button
                type="button"
                onClick={() => onAdd(item)}
                className={stepperButton}
                aria-label={`Increase ${item.name} quantity`}
              >
                <Plus size={16} aria-hidden="true" />
              </button>
            </div>
          )}
        </div>
      </div>
    </article>
  );
}

function CartPanel({
  cart,
  onClose,
  onAdd,
  onRemove,
  onClearItem,
  onCheckout,
}: {
  cart: CartState;
  onClose: () => void;
  onAdd: (item: MenuItem) => void;
  onRemove: (itemId: number) => void;
  onClearItem: (itemId: number) => void;
  onCheckout: () => void;
}) {
  const entries = cartToArray(cart);
  const total = cartTotal(cart);

  return (
    <div className="flex h-full min-h-0 flex-col">
      <div className="sd-sheet__header">
        <div className="flex min-w-0 flex-1 items-center gap-2">
          <ShoppingCart size={18} className="text-[var(--color-accent)]" aria-hidden="true" />
          <span className="sd-headline-sm truncate text-[var(--color-text)]">Your order bag</span>
          {entries.length > 0 && (
            <span className="sd-chip px-2 py-0.5 text-[11px]">
              {cartItemCount(cart)} {cartItemCount(cart) === 1 ? "item" : "items"}
            </span>
          )}
        </div>
        <button
          type="button"
          onClick={onClose}
          className="sd-btn sd-btn--ghost sd-btn--icon shrink-0"
          aria-label="Close order bag"
        >
          <X size={18} aria-hidden="true" />
        </button>
      </div>

      <div className="sd-sheet__body flex-1 space-y-3">
        {entries.length === 0 ? (
          <div className="sd-inset flex flex-col items-center justify-center gap-2 px-6 py-12 text-center">
            <ShoppingCart
              size={32}
              strokeWidth={1.5}
              className="text-[var(--color-text-secondary)]"
              aria-hidden="true"
            />
            <p className="sd-label-lg text-[var(--color-text)]">Your bag is empty</p>
            <p className="sd-body text-[var(--color-text-secondary)]">
              Add a dish from the menu to start your order.
            </p>
          </div>
        ) : (
          entries.map((entry) => (
            <div key={entry.menu_item_id} className="sd-inset p-3">
              <div className="flex items-start justify-between gap-2">
                <div className="min-w-0 flex-1">
                  <p className="truncate text-sm font-semibold text-[var(--color-text)]">
                    {entry.item.name}
                  </p>
                  <p className="mt-0.5 text-xs text-[var(--color-text-secondary)]">
                    {formatPrice(entry.item.price)} each
                  </p>
                </div>
                <button
                  type="button"
                  onClick={() => onClearItem(entry.menu_item_id)}
                  className="grid h-11 w-11 shrink-0 place-items-center rounded-full text-[var(--color-text-secondary)] transition-colors hover:text-[var(--color-danger)]"
                  aria-label={`Remove ${entry.item.name} from bag`}
                >
                  <Trash2 size={16} aria-hidden="true" />
                </button>
              </div>

              <div className="mt-2 flex items-center justify-between gap-3">
                <div className="flex items-center gap-2">
                  <button
                    type="button"
                    onClick={() => onRemove(entry.menu_item_id)}
                    className={stepperButton}
                    aria-label={`Decrease ${entry.item.name} quantity`}
                  >
                    <Minus size={16} aria-hidden="true" />
                  </button>
                  <span className="w-6 text-center text-sm font-bold text-[var(--color-text)]">
                    {entry.quantity}
                  </span>
                  <button
                    type="button"
                    onClick={() => onAdd(entry.item)}
                    className={stepperButton}
                    aria-label={`Increase ${entry.item.name} quantity`}
                  >
                    <Plus size={16} aria-hidden="true" />
                  </button>
                </div>
                <span className="text-sm font-bold text-[var(--color-accent)]">
                  {formatCurrency(parseFloat(entry.item.price) * entry.quantity)}
                </span>
              </div>
            </div>
          ))
        )}
      </div>

      {entries.length > 0 && (
        <div className="shrink-0 space-y-3 border-t border-[var(--color-border)] bg-[var(--color-surface)] px-5 py-4">
          <div className="flex items-center justify-between">
            <span className="sd-label text-[var(--color-text-secondary)]">Subtotal</span>
            <span className="sd-headline-sm text-[var(--color-text)]">
              {formatCurrency(total)}
            </span>
          </div>
          <p className="sd-hint">Delivery fee is selected at checkout.</p>
          <button
            type="button"
            onClick={onCheckout}
            className="sd-btn sd-btn--primary sd-btn--block"
          >
            Go to checkout
            <ChevronRight size={16} aria-hidden="true" />
          </button>
        </div>
      )}
    </div>
  );
}

// ─── Main Page ────────────────────────────────────────────────────────────────

export default function DeliveryPage() {
  const { content } = useRestaurantContent();
  const navigate = useNavigate();

  const [categories, setCategories] = useState<MenuCategory[]>([]);
  const [, setZones] = useState<DeliveryZone[]>([]);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState<string | null>(null);
  const [selectedCategoryId, setSelectedCategoryId] = useState<number | null>(null);
  const [search, setSearch] = useState("");
  const [cart, setCart] = useState<CartState>({});
  const [cartOpen, setCartOpen] = useState(false);

  // Set page title
  useEffect(() => {
    document.title = "Home Delivery | Special Delicacies";
  }, []);

  // Fetch menu + zones
  useEffect(() => {
    let ignore = false;

    async function load() {
      try {
        const [menuRes, zonesRes] = await Promise.all([
          cachedGet<ApiResponse<MenuCategory[]>>("/menu"),
          cachedGet<ApiResponse<DeliveryZone[]>>("/delivery-zones"),
        ]);
        if (ignore) return;

        if (menuRes.data?.success && Array.isArray(menuRes.data.data)) {
          const cats = menuRes.data.data;
          setCategories(cats);
          if (cats.length > 0) setSelectedCategoryId(cats[0].id);
        }

        if (zonesRes.data?.success && Array.isArray(zonesRes.data.data)) {
          const activeZones = zonesRes.data.data.filter((z) => z.is_active);
          setZones(activeZones);
          saveZonesToSession(activeZones);
        }
      } catch {
        if (!ignore) {
          setError("Unable to load the delivery menu right now. Please try again.");
        }
      } finally {
        if (!ignore) {
          setLoading(false);
        }
      }
    }

    load();

    return () => {
      ignore = true;
    };
  }, []);

  const handleAdd = useCallback((item: MenuItem) => {
    setCart((prev) => {
      const existing = prev[item.id];
      const next: CartState = {
        ...prev,
        [item.id]: existing
          ? { ...existing, quantity: existing.quantity + 1 }
          : {
              menu_item_id: item.id,
              item,
              quantity: 1,
              special_instructions: "",
            },
      };
      return next;
    });
  }, []);

  const handleRemove = useCallback((itemId: number) => {
    setCart((prev) => {
      const existing = prev[itemId];
      if (!existing) return prev;
      if (existing.quantity <= 1) {
        const next = { ...prev };
        delete next[itemId];
        return next;
      }
      return {
        ...prev,
        [itemId]: { ...existing, quantity: existing.quantity - 1 },
      };
    });
  }, []);

  const handleClearItem = useCallback((itemId: number) => {
    setCart((prev) => {
      const next = { ...prev };
      delete next[itemId];
      return next;
    });
  }, []);

  const handleCheckout = useCallback(() => {
    saveCartToSession(cart);
    navigate("/delivery/checkout");
  }, [cart, navigate]);

  // Filtered items
  const filteredItems = useMemo(() => {
    const q = search.trim().toLowerCase();
    const allItems: MenuItem[] = categories.flatMap((c) =>
      c.available_items ?? c.items ?? []
    );

    if (q) {
      return allItems.filter(
        (item) =>
          item.name.toLowerCase().includes(q) ||
          (item.description ?? "").toLowerCase().includes(q)
      );
    }

    if (selectedCategoryId !== null) {
      const cat = categories.find((c) => c.id === selectedCategoryId);
      return cat?.available_items ?? cat?.items ?? [];
    }

    return allItems;
  }, [categories, selectedCategoryId, search]);

  const itemCount = cartItemCount(cart);
  const subtotal = cartTotal(cart);

  return (
    <div className="flex min-h-screen flex-col bg-[var(--color-background)]">
      {/* Utility bar */}
      <header className="sd-glass sticky top-0 z-40 border-b border-[var(--color-border)]">
        <div className="sd-container flex h-16 items-center justify-between gap-4">
          <Link to="/" className="flex min-w-0 items-center gap-2.5">
            {content.restaurant_logo ? (
              <img
                src={assetUrl(content.restaurant_logo) ?? undefined}
                alt={content.restaurant_name}
                className="h-9 w-9 rounded-lg object-contain"
              />
            ) : (
              <span className="grid h-9 w-9 shrink-0 place-items-center rounded-lg bg-[var(--color-surface-secondary)] text-[var(--color-accent)]">
                <UtensilsCrossed size={18} aria-hidden="true" />
              </span>
            )}
            <span className="min-w-0 leading-tight">
              <span className="block truncate text-sm font-bold text-[var(--color-text)]">
                {content.restaurant_name}
              </span>
              <span className="block text-[11px] font-semibold uppercase tracking-[0.14em] text-[var(--color-text-secondary)]">
                Home delivery
              </span>
            </span>
          </Link>

          <div className="flex shrink-0 items-center gap-2">
            <ThemeToggle />
            <button
              type="button"
              onClick={() => setCartOpen(true)}
              className="sd-btn sd-btn--solid relative"
              aria-label={`Open order bag, ${itemCount} items`}
            >
              <ShoppingCart size={18} aria-hidden="true" />
              <span className="hidden sm:inline">Bag</span>
              {itemCount > 0 && (
                <span className="absolute -right-1 -top-1 grid h-5 min-w-5 place-items-center rounded-full bg-[var(--color-accent)] px-1 text-[11px] font-bold text-[var(--color-on-accent)]">
                  {itemCount > 99 ? "99+" : itemCount}
                </span>
              )}
            </button>
          </div>
        </div>
      </header>

      <PageHeader
        eyebrow="Home delivery"
        title="Order from our kitchen"
        subtitle="Pick your favourites, tell us where to bring them, and we will handle the rest."
        actions={
          <Link to="/menu" className="sd-btn sd-btn--secondary">
            Browse the full menu
          </Link>
        }
      />

      {/* Body */}
      <div className="sd-container flex w-full flex-1 items-start gap-6 pb-[calc(104px+env(safe-area-inset-bottom,0px))] pt-6 lg:pb-10">
        <main className="min-w-0 flex-1">
          {/* Search */}
          <div className="relative mb-4">
            <Search
              size={16}
              className="pointer-events-none absolute left-4 top-1/2 -translate-y-1/2 text-[var(--color-text-secondary)]"
              aria-hidden="true"
            />
            <input
              type="search"
              placeholder="Search dishes…"
              value={search}
              onChange={(e) => {
                setSearch(e.target.value);
                if (e.target.value) setSelectedCategoryId(null);
              }}
              aria-label="Search the delivery menu"
              className="sd-input sd-input--icon sd-input--icon-end"
            />
            {search && (
              <button
                type="button"
                onClick={() => setSearch("")}
                className="absolute right-1 top-1/2 grid h-11 w-11 -translate-y-1/2 place-items-center rounded-full text-[var(--color-text-secondary)] transition-colors hover:text-[var(--color-text)]"
                aria-label="Clear search"
              >
                <X size={16} aria-hidden="true" />
              </button>
            )}
          </div>

          {/* Category tabs */}
          {!search && categories.length > 0 && (
            <div className="sd-tabs mb-5" role="tablist" aria-label="Delivery menu categories">
              {categories.map((cat) => (
                <button
                  key={cat.id}
                  type="button"
                  role="tab"
                  aria-selected={selectedCategoryId === cat.id}
                  onClick={() => setSelectedCategoryId(cat.id)}
                  className="sd-tab"
                >
                  {cat.name}
                </button>
              ))}
            </div>
          )}

          {/* Content */}
          {loading ? (
            <LoadingSpinner message="Loading the delivery menu…" />
          ) : error ? (
            <ErrorState message={error} onRetry={() => window.location.reload()} />
          ) : filteredItems.length === 0 ? (
            <EmptyState
              title={search ? `No dishes match “${search}”` : "Nothing available in this category"}
              description={
                search
                  ? "Try a different search term or clear the search to see the full menu."
                  : "Our kitchen is refreshing this section. Please check another category."
              }
            />
          ) : (
            <>
              {search && (
                <p className="sd-hint mb-4">
                  {filteredItems.length} result{filteredItems.length !== 1 ? "s" : ""} for “{search}”
                </p>
              )}
              <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-3">
                {filteredItems.map((item) => (
                  <MenuItemCard
                    key={item.id}
                    item={item}
                    quantity={cart[item.id]?.quantity ?? 0}
                    onAdd={handleAdd}
                    onRemove={handleRemove}
                  />
                ))}
              </div>
            </>
          )}
        </main>

        {/* Desktop order bag */}
        <aside className="hidden w-80 shrink-0 lg:block">
          <div className="sd-card sticky top-24 flex h-[calc(100vh-8rem)] flex-col">
            <CartPanel
              cart={cart}
              onClose={() => {}}
              onAdd={handleAdd}
              onRemove={handleRemove}
              onClearItem={handleClearItem}
              onCheckout={handleCheckout}
            />
          </div>
        </aside>
      </div>

      {/* Mobile sticky order bar */}
      {itemCount > 0 && (
        <div className="fixed inset-x-3 bottom-[calc(12px+env(safe-area-inset-bottom,0px))] z-40 lg:hidden">
          <button
            type="button"
            onClick={() => setCartOpen(true)}
            className="sd-btn sd-btn--primary sd-btn--lg w-full justify-between px-5 shadow-[var(--shadow-lg)]"
          >
            <span className="flex items-center gap-2">
              <span className="grid h-7 min-w-7 place-items-center rounded-full bg-black/15 px-1 text-xs font-bold">
                {itemCount}
              </span>
              <span className="text-sm font-semibold">Order bag</span>
            </span>
            <span className="flex items-center gap-2">
              <span className="text-sm font-bold">{formatCurrency(subtotal)}</span>
              <span className="rounded-full bg-black/15 px-2.5 py-1 text-[11px] font-semibold">
                View
              </span>
            </span>
          </button>
        </div>
      )}

      {/* Mobile order-bag bottom sheet */}
      {cartOpen && (
        <div
          className="sd-overlay lg:hidden"
          role="presentation"
          onClick={() => setCartOpen(false)}
        >
          <div
            className="sd-sheet max-h-[88dvh]"
            role="dialog"
            aria-modal="true"
            aria-label="Your order bag"
            onClick={(event) => event.stopPropagation()}
          >
            <div className="sd-sheet__handle" aria-hidden="true" />
            <CartPanel
              cart={cart}
              onClose={() => setCartOpen(false)}
              onAdd={handleAdd}
              onRemove={handleRemove}
              onClearItem={handleClearItem}
              onCheckout={handleCheckout}
            />
          </div>
        </div>
      )}

      {/* Delivery info strip */}
      <div className="hidden border-t border-[var(--color-border)] bg-[var(--color-surface)] py-3 md:block">
        <p className="sd-hint flex items-center justify-center gap-2 text-center">
          <Bike size={14} aria-hidden="true" />
          Fast home delivery across our service zones · Delivery fee applied at checkout
        </p>
      </div>
    </div>
  );
}
