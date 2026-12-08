import { useEffect, useState } from "react";
import { Link, useParams } from "react-router-dom";
import { ArrowLeft, Building2, FileText, GraduationCap, UtensilsCrossed } from "lucide-react";
import customerApi from "@/lib/customerApi";

type Props = {
  title: string;
  subtitle: string;
  endpoint?: string;
  backTo?: string;
  backLabel?: string;
  kind?: "documents" | "payments" | "corporate" | "school" | "menu" | "contracts";
};

export default function CustomerPortalModulePage({
  title,
  subtitle,
  endpoint,
  backTo = "/account",
  backLabel = "Back to account",
  kind = "documents",
}: Props) {
  const params = useParams();
  const [rows, setRows] = useState<Array<Record<string, unknown>>>([]);
  const [loading, setLoading] = useState(Boolean(endpoint));

  useEffect(() => {
    if (!endpoint) return;
    setLoading(true);
    customerApi
      .get<{ data: unknown }>(endpoint)
      .then((res) => {
        const d = res.data.data;
        if (Array.isArray(d)) setRows(d as Array<Record<string, unknown>>);
        else if (d && typeof d === "object") setRows([d as Record<string, unknown>]);
        else setRows([]);
      })
      .catch(() => setRows([]))
      .finally(() => setLoading(false));
  }, [endpoint]);

  const paramEntries = Object.entries(params).filter(([, v]) => Boolean(v));

  return (
    <div className="mx-auto max-w-5xl space-y-6 px-4 py-8 md:py-10">
      <Link to={backTo} className="inline-flex items-center gap-2 text-sm font-bold no-underline text-[var(--color-accent)] hover:underline">
        <ArrowLeft className="h-4 w-4" /> {backLabel}
      </Link>

      <div className="pub-card overflow-hidden p-6">
        <div className="flex flex-wrap items-start justify-between gap-4">
          <div>
            <h1 className="font-display text-2xl sm:text-3xl font-extrabold text-[var(--color-text)]">{title}</h1>
            <p className="mt-1.5 text-sm text-[var(--color-text-secondary)]">{subtitle}</p>
            {paramEntries.length > 0 && (
              <div className="mt-3 flex flex-wrap gap-2">
                {paramEntries.map(([k, v]) => (
                  <span key={k} className="rounded-full bg-[var(--accent-bg)] px-3 py-1 text-xs font-bold text-[var(--color-accent)]">
                    {k}: {v}
                  </span>
                ))}
              </div>
            )}
          </div>
          <span className="grid h-12 w-12 shrink-0 place-items-center rounded-2xl bg-[var(--accent-bg)] text-[var(--color-accent)]">
            {kind === "corporate" && <Building2 className="h-6 w-6" />}
            {kind === "school" && <GraduationCap className="h-6 w-6" />}
            {kind === "menu" && <UtensilsCrossed className="h-6 w-6" />}
            {(kind === "documents" || kind === "payments" || kind === "contracts") && <FileText className="h-6 w-6" />}
          </span>
        </div>
      </div>

      {kind === "corporate" && (
        <div className="flex flex-wrap gap-2.5">
          <Link to="/account/corporate/1/menu" className="btn-accent !px-4 !py-2 !text-xs">Weekly Corporate Menu</Link>
          <Link to="/account/corporate/1/orders" className="btn-ghost !px-4 !py-2 !text-xs">Corporate Orders</Link>
          <Link to="/account/corporate/1/orders/new" className="btn-ghost !px-4 !py-2 !text-xs">Place Group Order</Link>
          <Link to="/account/organisations/1/contracts" className="btn-ghost !px-4 !py-2 !text-xs">Service Contracts</Link>
        </div>
      )}

      {kind === "school" && (
        <div className="flex flex-wrap gap-2.5">
          <Link to="/account/schools/2" className="btn-accent !px-4 !py-2 !text-xs">Ridge International Academy</Link>
          <Link to="/account/schools/2/students" className="btn-ghost !px-4 !py-2 !text-xs">Student Roster</Link>
          <Link to="/account/schools/2/menus" className="btn-ghost !px-4 !py-2 !text-xs">Weekly School Menu</Link>
          <Link to="/account/schools/2/orders" className="btn-ghost !px-4 !py-2 !text-xs">School Orders</Link>
        </div>
      )}

      <div className="pub-card p-6">
        {loading ? (
          <p className="text-sm text-[var(--color-text-secondary)]">Loading records…</p>
        ) : rows.length === 0 ? (
          <p className="text-sm text-[var(--color-text-secondary)]">
            No active records found in this section yet.
          </p>
        ) : (
          <div className="grid grid-cols-1 sm:grid-cols-2 gap-3.5">
            {rows.map((row, index) => (
              <div key={String(row.id ?? index)} className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-background)] p-4">
                <p className="font-display font-bold text-[var(--color-text)]">
                  {String(row.name ?? row.title ?? row.reference ?? `Record #${index + 1}`)}
                </p>
                {Boolean(row.description) && (
                  <p className="mt-1 text-xs leading-relaxed text-[var(--color-text-secondary)]">{String(row.description)}</p>
                )}
                <div className="mt-3 flex flex-wrap gap-1.5 text-[11px] text-[var(--color-text-secondary)]">
                  {Object.entries(row)
                    .filter(([k, v]) => !["name", "title", "description", "available_items"].includes(k) && (typeof v === "string" || typeof v === "number"))
                    .slice(0, 5)
                    .map(([k, v]) => (
                      <span key={k} className="rounded-lg border border-[var(--color-border)] bg-[var(--color-surface)] px-2 py-0.5 font-medium">
                        {k.replace(/_/g, " ")}: {String(v)}
                      </span>
                    ))}
                </div>
              </div>
            ))}
          </div>
        )}
      </div>
    </div>
  );
}
