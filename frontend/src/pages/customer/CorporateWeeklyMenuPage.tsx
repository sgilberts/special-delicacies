import { useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import customerApi from "@/lib/customerApi";

type MenuItem = {
  id: number;
  name: string;
  description: string | null;
  unit_price: string;
  available_days: number[];
  is_enabled: boolean;
};
type Menu = {
  id: number;
  reference: string;
  title: string;
  week_start: string;
  week_end: string;
  order_cutoff_at: string | null;
  cutoff_passed: boolean;
  notes: string | null;
  items: MenuItem[];
};

const dayNames = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];

export default function CorporateWeeklyMenuPage() {
  const { organisationId } = useParams();
  const [menus, setMenus] = useState<Menu[]>([]);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    if (!organisationId) return;
    customerApi.get<{ data: Menu[] }>(`/customer/organisations/${organisationId}/weekly-menus`)
      .then((response) => {
        setMenus(response.data.data);
        setSelectedId(response.data.data[0]?.id ?? null);
      })
      .catch(() => setError("We could not load the weekly menus for this organisation."))
      .finally(() => setLoading(false));
  }, [organisationId]);

  const selected = menus.find((menu) => menu.id === selectedId) ?? null;

  return (
    <main className="mx-auto max-w-5xl space-y-5 px-4 py-8 sm:px-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <Link to="/account/corporate" className="text-sm font-semibold text-[var(--color-accent)]">← Corporate meals</Link>
          <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">Weekly menus</h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Published menus your organisation can order from.</p>
        </div>
        {selected && !selected.cutoff_passed && (
          <Link to={`/account/corporate/${organisationId}/orders/new?menu=${selected.id}`} className="inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-4 text-sm font-semibold text-white no-underline">Order from this menu</Link>
        )}
      </div>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}
      {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading weekly menus…</p>}

      {!loading && !error && menus.length === 0 && (
        <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={{ borderColor: "var(--color-border)" }}>
          No weekly menu has been published for your organisation yet. Please check back later.
        </p>
      )}

      {menus.length > 0 && (
        <div className="flex flex-wrap gap-2">
          {menus.map((menu) => (
            <button key={menu.id} type="button" onClick={() => setSelectedId(menu.id)}
              className={`min-h-11 rounded-xl border px-4 text-sm font-semibold ${menu.id === selectedId ? "bg-[var(--color-accent)] text-white" : "bg-[var(--color-surface)] text-[var(--color-text)]"}`}
              style={{ borderColor: "var(--color-border)" }}>
              {menu.title}
            </button>
          ))}
        </div>
      )}

      {selected && (
        <section className="space-y-4 rounded-2xl border bg-[var(--color-surface)] p-5" style={{ borderColor: "var(--color-border)" }}>
          <div className="flex flex-wrap items-start justify-between gap-2">
            <div>
              <h2 className="text-lg font-bold text-[var(--color-text)]">{selected.title}</h2>
              <p className="text-sm text-[var(--color-text-secondary)]">{selected.week_start} – {selected.week_end}</p>
              {selected.notes && <p className="mt-1 text-sm text-[var(--color-text-secondary)]">{selected.notes}</p>}
            </div>
            {selected.cutoff_passed && <span className="rounded-full bg-[var(--color-warning)]/10 px-3 py-1 text-xs font-bold text-[var(--color-warning)]">Ordering closed</span>}
          </div>

          <ul className="divide-y" style={{ borderColor: "var(--color-border)" }}>
            {selected.items.filter((item) => item.is_enabled).map((item) => (
              <li key={item.id} className="flex flex-wrap items-start justify-between gap-3 py-3">
                <div>
                  <p className="font-semibold text-[var(--color-text)]">{item.name}</p>
                  {item.description && <p className="text-sm text-[var(--color-text-secondary)]">{item.description}</p>}
                  <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                    {item.available_days.length === 0 ? "Every day" : item.available_days.map((day) => dayNames[day - 1] ?? day).join(", ")}
                  </p>
                </div>
                <span className="font-bold text-[var(--color-text)]">GH₵ {item.unit_price}</span>
              </li>
            ))}
          </ul>
        </section>
      )}
    </main>
  );
}
