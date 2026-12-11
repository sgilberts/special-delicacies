import { useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { ArrowLeft, UtensilsCrossed } from "lucide-react";
import customerApi from "@/lib/customerApi";
import PageHeader from "@/components/public/PageHeader";
import { MotionPage } from "@/components/ui/MotionPrimitives";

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
    <div>
      <PageHeader
        eyebrow="Corporate meals"
        title="Weekly menus"
        subtitle="Published menus your organisation can order from."
        align="start"
        actions={
          <>
            {selected && !selected.cutoff_passed && (
              <Link to={`/account/corporate/${organisationId}/orders/new?menu=${selected.id}`} className="sd-btn sd-btn--primary">
                Order from this menu
              </Link>
            )}
            <Link to="/account/corporate" className="sd-btn sd-btn--ghost sd-btn--sm">
              <ArrowLeft size={15} aria-hidden="true" /> Corporate meals
            </Link>
          </>
        }
      />

      <MotionPage className="sd-container grid max-w-5xl gap-5 py-8 sm:py-10">
        {error && <p role="alert" className="rounded-[var(--radius-md)] bg-[color-mix(in_srgb,var(--color-danger)_10%,transparent)] p-4 text-sm text-[var(--color-danger)]">{error}</p>}
        {loading && <p className="text-sm text-[var(--color-text-secondary)]">Loading weekly menus…</p>}

        {!loading && !error && menus.length === 0 && (
          <p className="sd-panel text-sm text-[var(--color-text-secondary)]">
            No weekly menu has been published for your organisation yet. Please check back later.
          </p>
        )}

        {menus.length > 0 && (
          <div className="sd-tabs" role="tablist" aria-label="Weekly menus">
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
                {selected.notes && <p className="sd-body mt-1 text-[var(--color-text-secondary)]">{selected.notes}</p>}
              </div>
              {selected.cutoff_passed && <span className="sd-chip">Ordering closed</span>}
            </div>

            <ul className="divide-y divide-[var(--color-border)]">
              {selected.items.filter((item) => item.is_enabled).map((item) => (
                <li key={item.id} className="flex flex-wrap items-start justify-between gap-3 p-4 sm:p-5">
                  <div className="flex min-w-0 items-start gap-3">
                    <span className="grid h-9 w-9 shrink-0 place-items-center rounded-full bg-[color-mix(in_srgb,var(--color-accent)_12%,transparent)] text-[var(--color-accent)]">
                      <UtensilsCrossed size={16} aria-hidden="true" />
                    </span>
                    <div>
                      <p className="sd-label text-[var(--color-text)]">{item.name}</p>
                      {item.description && <p className="sd-body text-[var(--color-text-secondary)]">{item.description}</p>}
                      <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                        {item.available_days.length === 0 ? "Every day" : item.available_days.map((day) => dayNames[day - 1] ?? day).join(", ")}
                      </p>
                    </div>
                  </div>
                  <span className="sd-label-lg font-bold text-[var(--color-text)]">GH₵ {item.unit_price}</span>
                </li>
              ))}
            </ul>
          </section>
        )}
      </MotionPage>
    </div>
  );
}
