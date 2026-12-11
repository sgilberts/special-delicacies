import { useEffect, useMemo, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { ArrowLeft, UtensilsCrossed } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import { MotionPage } from "@/components/ui/MotionPrimitives";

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
    <div>
      <PageHeader
        eyebrow="School account"
        title="Weekly school menus"
        subtitle="Published menus your school can order from."
        align="start"
        actions={
          <>
            {selected && !selected.cutoff_passed && (
              <Link to={`/account/schools/${organisationId}/orders/new?menu=${selected.id}`} className="sd-btn sd-btn--primary">
                Place a meal order
              </Link>
            )}
            <Link to={`/account/schools/${organisationId}`} className="sd-btn sd-btn--ghost sd-btn--sm">
              <ArrowLeft size={15} aria-hidden="true" /> School account
            </Link>
          </>
        }
      />

      <MotionPage className="sd-container grid max-w-5xl gap-5 py-8 sm:py-10">
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>}
        {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading menus…</p>}
        {!loading && !error && menus.length === 0 && (
          <p className="sd-panel text-sm text-[var(--color-text-secondary)]">
            No published school menu is available right now. Your restaurant will publish the next week's menu.
          </p>
        )}

        {menus.length > 1 && (
          <div className="sd-tabs" role="tablist" aria-label="School menus">
            {menus.map((menu) => (
              <button
                key={menu.id}
                type="button"
                role="tab"
                aria-selected={menu.id === selectedId}
                onClick={() => setSelectedId(menu.id)}
                className="sd-tab"
              >
                {menu.title}
              </button>
            ))}
          </div>
        )}

        {selected && (
          <section className="sd-card">
            <div className="flex flex-wrap items-start justify-between gap-2 border-b border-[var(--color-border)] p-5">
              <div>
                <h2 className="sd-headline-md">{selected.title}</h2>
                <p className="sd-body mt-1 text-[var(--color-text-secondary)]">{selected.week_start} – {selected.week_end}</p>
                {selected.publication_notes && <p className="sd-body mt-1 text-[var(--color-text-secondary)]">{selected.publication_notes}</p>}
              </div>
              {selected.cutoff_passed && <span className="sd-chip">Ordering closed</span>}
            </div>

            <div className="grid gap-5 p-5">
              {serviceDates.map((date) => {
                const meals = selected.items.filter(
                  (item) => item.is_enabled && (item.available_days.length === 0 || item.available_days.includes(isoWeekday(date))),
                );
                return (
                  <div key={date}>
                    <h3 className="sd-eyebrow">{formatDate(date)}</h3>
                    {meals.length === 0 ? (
                      <p className="mt-2 text-sm text-[var(--color-text-secondary)]">No meals are served on this date.</p>
                    ) : (
                      <ul className="mt-2 divide-y divide-[var(--color-border)]">
                        {meals.map((item) => (
                          <li key={`${date}-${item.id}`} className="flex flex-wrap items-start justify-between gap-3 py-3">
                            <div className="flex min-w-0 max-w-xl items-start gap-3">
                              <span className="grid h-8 w-8 shrink-0 place-items-center rounded-full bg-[color-mix(in_srgb,var(--color-accent)_12%,transparent)] text-[var(--color-accent)]">
                                <UtensilsCrossed size={14} aria-hidden="true" />
                              </span>
                              <div>
                                <p className="font-semibold text-[var(--color-text)]">{item.name}</p>
                                {item.description && <p className="text-sm text-[var(--color-text-secondary)]">{item.description}</p>}
                                {item.ingredients && <p className="mt-1 text-xs text-[var(--color-text-secondary)]">Ingredients: {item.ingredients}</p>}
                                <div className="mt-1.5 flex flex-wrap gap-1">
                                  {item.dietary_tags.map((tag) => (
                                    <span key={tag} className="sd-chip px-2 py-0.5 text-[11px]">{tag}</span>
                                  ))}
                                  {item.capacity !== null && (
                                    <span className="sd-chip px-2 py-0.5 text-[11px]">Up to {item.capacity} portions</span>
                                  )}
                                </div>
                              </div>
                            </div>
                            <span className="sd-label-lg font-bold text-[var(--color-text)]">GH₵ {item.unit_price}</span>
                          </li>
                        ))}
                      </ul>
                    )}
                  </div>
                );
              })}
            </div>

            <p className="sd-hint border-t border-[var(--color-border)] p-5">
              Allergen information is recorded by your school and shown to the kitchen with each order. The kitchen must
              verify ingredients and preparation; the system does not certify a meal as allergy-safe.
            </p>
          </section>
        )}
      </MotionPage>
    </div>
  );
}
