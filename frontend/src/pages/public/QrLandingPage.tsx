import { useEffect, useState } from "react";
import { Link, useNavigate, useParams } from "react-router-dom";
import { Minus, Plus, Utensils } from "lucide-react";
import api from "@/lib/api";
import ThemeToggle from "@/components/public/ThemeToggle";
import { calculateBagSummary, formatCedis, resolveDishImage } from "@/lib/hospitality";
import type { ApiResponse, MenuCategory, MenuItem } from "@/types/api";

export default function QrLandingPage() {
  const { token = "tbl-t1-demo" } = useParams();
  const navigate = useNavigate();
  const [table, setTable] = useState<{ table_number: string; seating_area_name: string } | null>(null);
  const [categories, setCategories] = useState<MenuCategory[]>([]);
  const [bag, setBag] = useState<Array<{ item: MenuItem; qty: number }>>([]);
  const [placing, setPlacing] = useState(false);

  useEffect(() => {
    api.get(`/table-lookup/${encodeURIComponent(token)}`).then((res) => setTable(res.data.data)).catch(() => setTable({ table_number: "T1", seating_area_name: "Main Dining Hall" }));
    api.get<ApiResponse<MenuCategory[]>>("/menu").then((res) => setCategories(res.data.data ?? [])).catch(() => undefined);
  }, [token]);

  const adjust = (item: MenuItem, delta: number) => {
    setBag((prev) => {
      const found = prev.find((l) => l.item.id === item.id);
      if (!found && delta > 0) return [...prev, { item, qty: 1 }];
      return prev
        .map((l) => (l.item.id === item.id ? { ...l, qty: l.qty + delta } : l))
        .filter((l) => l.qty > 0);
    });
  };

  async function placeDineInOrder() {
    if (bag.length === 0) return;
    setPlacing(true);
    try {
      const res = await api.post<{ data: { order: { order_number: string } } }>("/orders", {
        order_type: "dine_in",
        table_number: table?.table_number ?? "T1",
        customer_name: `Table ${table?.table_number ?? "T1"} Guest`,
        payment_method: "pay_at_table",
        items: bag.map((l) => ({ menu_item_id: l.item.id, quantity: l.qty })),
      });
      navigate(`/track-order?order=${encodeURIComponent(res.data.data.order.order_number)}`);
    } finally {
      setPlacing(false);
    }
  }

  const summary = calculateBagSummary(bag.map((b) => ({ price: b.item.price, quantity: b.qty })));

  return (
    <div className="min-h-screen bg-[var(--color-background)] pb-[calc(6rem+env(safe-area-inset-bottom,0px))]">
      <header
        className="sticky top-0 z-30 border-b border-[var(--color-border)] backdrop-blur-md px-4 py-3 flex items-center justify-between gap-3"
        style={{ background: "color-mix(in srgb, var(--color-surface) 92%, transparent)" }}
      >
        <div className="flex items-center gap-3">
          <span
            className="grid h-10 w-10 place-items-center rounded-xl text-white shadow-sm"
            style={{ background: "var(--gradient-sunset-spice)" }}
          >
            <Utensils size={18} />
          </span>
          <div>
            <p className="font-display font-extrabold text-sm">Table {table?.table_number ?? "—"}</p>
            <p className="text-xs text-[var(--color-text-secondary)]">{table?.seating_area_name ?? "Special Delicacies"}</p>
          </div>
        </div>
        <div className="flex items-center gap-2">
          <Link to="/menu" className="rounded-full border border-[var(--color-border)] bg-[var(--color-surface-secondary)] px-3 py-1.5 text-xs font-bold text-[var(--color-accent)] no-underline">
            Full Menu
          </Link>
          <ThemeToggle />
        </div>
      </header>

      <div className="max-w-3xl mx-auto px-4 py-6 space-y-7">
        {categories.map((cat) => (
          <section key={cat.id} className="space-y-3">
            <h2 className="font-display text-lg font-extrabold border-b border-[var(--color-border)] pb-2">{cat.name}</h2>
            {(cat.available_items ?? []).map((item) => {
              const found = bag.find((l) => l.item.id === item.id);
              return (
                <div key={item.id} className="pub-card p-3.5 flex items-center justify-between gap-3.5">
                  <img
                    src={resolveDishImage(item.image_url, item.menu_category_id, item.slug)}
                    alt={item.name}
                    className="h-16 w-16 shrink-0 rounded-xl object-cover bg-[var(--color-surface-secondary)]"
                  />
                  <div className="min-w-0 flex-1">
                    <p className="font-display font-bold text-sm leading-snug">{item.name}</p>
                    <p className="tabular-nums mt-0.5 text-xs font-extrabold text-[var(--color-accent)]">{formatCedis(item.price)}</p>
                  </div>
                  {found ? (
                    <div className="flex items-center gap-1.5 shrink-0">
                      <button type="button" onClick={() => adjust(item, -1)} className="grid h-8 w-8 place-items-center rounded-full border border-[var(--color-border)]"><Minus size={13} /></button>
                      <span className="tabular-nums w-5 text-center text-sm font-extrabold">{found.qty}</span>
                      <button type="button" onClick={() => adjust(item, 1)} className="grid h-8 w-8 place-items-center rounded-full bg-[var(--color-accent)] text-white"><Plus size={13} /></button>
                    </div>
                  ) : (
                    <button type="button" onClick={() => adjust(item, 1)} className="btn-accent !min-h-9 !px-3.5 !py-1.5 !text-xs shrink-0">
                      <Plus size={13} /> Add
                    </button>
                  )}
                </div>
              );
            })}
          </section>
        ))}
      </div>

      {summary.itemCount > 0 && (
        <div
          className="fixed bottom-4 left-4 right-4 max-w-md mx-auto z-40"
          style={{ paddingBottom: "env(safe-area-inset-bottom, 0px)" }}
        >
          <button type="button" onClick={placeDineInOrder} disabled={placing} className="btn-accent w-full shadow-2xl justify-between px-5">
            <span>{placing ? "Sending to kitchen..." : `Send Table Order (${summary.itemCount})`}</span>
            <span className="tabular-nums font-extrabold">{formatCedis(summary.subtotal)}</span>
          </button>
        </div>
      )}
    </div>
  );
}
