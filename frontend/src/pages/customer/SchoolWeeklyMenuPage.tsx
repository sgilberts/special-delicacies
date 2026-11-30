import { useEffect, useMemo, useState } from "react";
import { Link, useParams } from "react-router-dom";
import customerApi from "@/lib/customerApi";
import { borderStyle, cardClass } from "@/components/school/ui";

type MenuItem = {
  id: number;
  name: string;
  description: string | null;
  ingredients: string | null;
  unit_price: string;
  available_days: number[];
  capacity: number | null;
  dietary_tags: string[];
  is_enabled: boolean;
};
type Menu = {
  id: number;
  reference: string;
  title: string;
  week_start: string;
  week_end: string;
  service_dates: string[];
  order_cutoff_at: string | null;
  cutoff_passed: boolean;
  notes: string | null;
  publication_notes: string | null;
  items: MenuItem[];
};

const dayNames = ["Mon", "Tue", "Wed", "Thu", "Fri", "Sat", "Sun"];

function isoWeekday(date: string): number {
  const day = new Date(`${date}T00:00:00Z`).getUTCDay();
  return day === 0 ? 7 : day;
}

function formatDate(date: string): string {
  return new Date(`${date}T00:00:00Z`).toLocaleDateString(undefined, {
    weekday: "long", day: "numeric", month: "short", timeZone: "UTC",
  });
}

export default function SchoolWeeklyMenuPage() {
  const { organisationId } = useParams();
  const [menus, setMenus] = useState<Menu[]>([]);
  const [selectedId, setSelectedId] = useState<number | null>(null);
  const [loading, setLoading] = useState(true);
  const [error, setError] = useState("");

  useEffect(() => {
    if (!organisationId) return;
    customerApi.get<{ data: Menu[] }>(`/customer/organisations/${organisationId}/school/weekly-menus`)
      .then((response) => {
        setMenus(response.data.data);
        setSelectedId(response.data.data[0]?.id ?? null);
      })
      .catch(() => setError("We could not load the school menus."))
      .finally(() => setLoading(false));
  }, [organisationId]);

  const selected = menus.find((menu) => menu.id === selectedId) ?? null;
  const serviceDates = useMemo(() => selected?.service_dates ?? [], [selected]);

  return (
    <main className="mx-auto max-w-5xl space-y-5 px-4 py-8 sm:px-6">
      <div className="flex flex-wrap items-start justify-between gap-3">
        <div>
          <Link to={`/account/schools/${organisationId}`} className="text-sm font-semibold text-[var(--color-accent)]">← School account</Link>
          <h1 className="mt-2 text-2xl font-bold text-[var(--color-text)]">Weekly school menus</h1>
          <p className="mt-1 text-sm text-[var(--color-text-secondary)]">Published menus your school can order from.</p>
        </div>
        {selected && !selected.cutoff_passed && (
          <Link
            to={`/account/schools/${organisationId}/orders/new?menu=${selected.id}`}
            className="inline-flex min-h-11 items-center rounded-xl bg-[var(--color-accent)] px-4 text-sm font-semibold text-white no-underline"
          >
            Place a meal order
          </Link>
        )}
      </div>

      {error && <p role="alert" className="rounded-xl bg-[var(--color-danger)]/10 p-4 text-sm text-[var(--color-danger)]">{error}</p>}
      {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading menus…</p>}
      {!loading && !error && menus.length === 0 && (
        <p className="rounded-xl border bg-[var(--color-surface)] p-5 text-sm text-[var(--color-text-secondary)]" style={borderStyle}>
          No published school menu is available right now. Your restaurant will publish the next week's menu.
        </p>
      )}

      {menus.length > 1 && (
        <div className="flex flex-wrap gap-2">
          {menus.map((menu) => (
            <button
              key={menu.id}
              type="button"
              onClick={() => setSelectedId(menu.id)}
              className={`min-h-11 rounded-xl border px-4 text-sm font-semibold ${menu.id === selectedId ? "bg-[var(--color-accent)] text-white" : "bg-[var(--color-surface)] text-[var(--color-text)]"}`}
              style={borderStyle}
            >
              {menu.title}
            </button>
          ))}
        </div>
      )}

      {selected && (
        <section className={cardClass} style={borderStyle}>
          <div className="flex flex-wrap items-start justify-between gap-2">
            <div>
              <h2 className="text-lg font-bold text-[var(--color-text)]">{selected.title}</h2>
              <p className="text-sm text-[var(--color-text-secondary)]">{selected.week_start} – {selected.week_end}</p>
              {selected.publication_notes && <p className="mt-1 text-sm text-[var(--color-text-secondary)]">{selected.publication_notes}</p>}
            </div>
            {selected.cutoff_passed && (
              <span className="rounded-full bg-[var(--color-warning)]/10 px-3 py-1 text-xs font-bold text-[var(--color-warning)]">Ordering closed</span>
            )}
          </div>

          <div className="space-y-5">
            {serviceDates.map((date) => {
              const meals = selected.items.filter(
                (item) => item.is_enabled && (item.available_days.length === 0 || item.available_days.includes(isoWeekday(date))),
              );
              return (
                <div key={date} className="space-y-2">
                  <h3 className="text-sm font-bold uppercase tracking-wide text-[var(--color-text-secondary)]">{formatDate(date)}</h3>
                  {meals.length === 0 ? (
                    <p className="text-sm text-[var(--color-text-secondary)]">No meals are served on this date.</p>
                  ) : (
                    <ul className="divide-y" style={borderStyle}>
                      {meals.map((item) => (
                        <li key={`${date}-${item.id}`} className="flex flex-wrap items-start justify-between gap-3 py-3">
                          <div className="max-w-xl">
                            <p className="font-semibold text-[var(--color-text)]">{item.name}</p>
                            {item.description && <p className="text-sm text-[var(--color-text-secondary)]">{item.description}</p>}
                            {item.ingredients && (
                              <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Ingredients: {item.ingredients}</p>
                            )}
                            <div className="mt-1 flex flex-wrap gap-1">
                              {item.dietary_tags.map((tag) => (
                                <span key={tag} className="rounded-full bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] px-2 py-0.5 text-[11px] font-semibold text-[var(--color-text-secondary)]">
                                  {tag}
                                </span>
                              ))}
                              {item.capacity !== null && (
                                <span className="rounded-full bg-[var(--color-surface-muted,rgba(0,0,0,0.05))] px-2 py-0.5 text-[11px] font-semibold text-[var(--color-text-secondary)]">
                                  Up to {item.capacity} portions
                                </span>
                              )}
                            </div>
                          </div>
                          <span className="font-bold text-[var(--color-text)]">GH₵ {item.unit_price}</span>
                        </li>
                      ))}
                    </ul>
                  )}
                </div>
              );
            })}
          </div>

          <p className="text-xs text-[var(--color-text-secondary)]">
            Allergen information is recorded by your school and shown to the kitchen with each order. The kitchen must
            verify ingredients and preparation; the system does not certify a meal as allergy-safe.
          </p>
        </section>
      )}
    </main>
  );
}
