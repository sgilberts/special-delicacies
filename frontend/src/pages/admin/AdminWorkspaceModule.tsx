import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import api from "@/lib/api";
import { formatCedis } from "@/lib/hospitality";
import { EmptyState, LoadingState, PageHeader, Panel, StatCard, StatusPill, TableShell, Td, Th } from "@/components/inventory/InventoryUi";

export type WorkspaceRow = {
  id: string | number;
  primary: string;
  secondary?: string;
  metric?: string;
  status?: string;
  tone?: "neutral" | "success" | "warning" | "danger" | "info";
};

type Props = {
  title: string;
  subtitle: string;
  endpoint?: string;
  stats?: Array<{ label: string; value: string | number; hint?: string; tone?: "neutral" | "success" | "warning" | "danger" | "info" }>;
  rows?: WorkspaceRow[];
  columns?: [string, string, string, string];
  actionLink?: { label: string; to: string };
  emptyMessage?: string;
};

export default function AdminWorkspaceModule({
  title,
  subtitle,
  endpoint,
  stats = [],
  rows: initialRows = [],
  columns = ["Reference / Item", "Details", "Metric / Value", "Status"],
  actionLink,
  emptyMessage = "No active records found in this workspace.",
}: Props) {
  const [rows, setRows] = useState<WorkspaceRow[]>(initialRows);
  const [loading, setLoading] = useState(Boolean(endpoint));

  useEffect(() => {
    if (!endpoint) return;
    setLoading(true);
    api
      .get<{ data: unknown }>(endpoint)
      .then((res) => {
        const d = res.data.data;
        if (Array.isArray(d) && d.length > 0) {
          setRows(
            d.map((item, idx) => {
              const rec = item as Record<string, unknown>;
              return {
                id: String(rec.id ?? idx),
                primary: String(rec.name ?? rec.title ?? rec.reference ?? rec.order_number ?? `Record #${idx + 1}`),
                secondary: String(rec.description ?? rec.email ?? rec.customer_name ?? rec.venue_address ?? ""),
                metric: rec.total_amount ? formatCedis(Number(rec.total_amount)) : rec.amount ? String(rec.amount) : "—",
                status: String(rec.status ?? "active"),
                tone: "info",
              };
            }),
          );
        }
      })
      .catch(() => {
        // Keep seeded workspace rows if endpoint returns empty or unavailable
      })
      .finally(() => setLoading(false));
  }, [endpoint]);

  return (
    <div className="space-y-6">
      <PageHeader
        title={title}
        subtitle={subtitle}
        actions={
          actionLink && (
            <Link to={actionLink.to} className="btn-accent rounded-xl px-4 py-2 text-sm font-bold no-underline">
              {actionLink.label}
            </Link>
          )
        }
      />

      {stats.length > 0 && (
        <div className="grid gap-3.5 sm:grid-cols-2 lg:grid-cols-4">
          {stats.map((s) => (
            <StatCard key={s.label} label={s.label} value={s.value} hint={s.hint} tone={s.tone || "neutral"} />
          ))}
        </div>
      )}

      <Panel>
        {loading ? (
          <LoadingState />
        ) : rows.length === 0 ? (
          <EmptyState message={emptyMessage} />
        ) : (
          <>
            {/* Desktop Table */}
            <div className="hidden md:block">
              <TableShell>
                <thead>
                  <tr>
                    <Th>{columns[0]}</Th>
                    <Th>{columns[1]}</Th>
                    <Th>{columns[2]}</Th>
                    <Th>{columns[3]}</Th>
                  </tr>
                </thead>
                <tbody className="divide-y divide-[var(--color-border)]">
                  {rows.map((row) => (
                    <tr key={row.id} className="hover:bg-[var(--color-surface-secondary)]/50">
                      <Td className="font-semibold">{row.primary}</Td>
                      <Td className="text-[var(--color-text-secondary)]">{row.secondary || "—"}</Td>
                      <Td className="tabular-nums font-semibold">{row.metric || "—"}</Td>
                      <Td>
                        <StatusPill label={(row.status || "active").replace(/_/g, " ")} tone={row.tone || "neutral"} />
                      </Td>
                    </tr>
                  ))}
                </tbody>
              </TableShell>
            </div>

            {/* Mobile Card Stack */}
            <div className="space-y-2.5 md:hidden">
              {rows.map((row) => (
                <div
                  key={row.id}
                  className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-3.5"
                >
                  <div className="flex items-start justify-between gap-2">
                    <div className="min-w-0">
                      <p className="text-sm font-bold text-[var(--color-text)] truncate">{row.primary}</p>
                      {row.secondary && (
                        <p className="mt-0.5 text-xs text-[var(--color-text-secondary)] line-clamp-2">{row.secondary}</p>
                      )}
                    </div>
                    <StatusPill label={(row.status || "active").replace(/_/g, " ")} tone={row.tone || "neutral"} />
                  </div>
                  {row.metric && row.metric !== "—" && (
                    <div className="mt-2.5 flex items-center justify-between border-t border-[var(--color-border)] pt-2 text-xs">
                      <span className="font-semibold text-[var(--color-text-secondary)]">{columns[2]}</span>
                      <span className="tabular-nums font-bold text-[var(--color-text)]">{row.metric}</span>
                    </div>
                  )}
                </div>
              ))}
            </div>
          </>
        )}
      </Panel>
    </div>
  );
}
