import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import api from "@/lib/api";
import { formatCedis } from "@/lib/hospitality";
import DataTable, { type DataTableColumn } from "@/components/ui/DataTable";
import { PageHeader, Panel, StatCard, StatusPill } from "@/components/inventory/InventoryUi";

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

  const tableColumns: DataTableColumn<WorkspaceRow>[] = [
    { key: "primary", label: columns[0], cardTitle: true, cellClassName: "font-semibold", sortValue: (row) => row.primary, sortType: "reference", render: (row) => row.primary },
    {
      key: "secondary",
      label: columns[1],
      sortValue: (row) => row.secondary,
      sortType: "text",
      render: (row) => <span className="text-[var(--color-text-secondary)]">{row.secondary || "—"}</span>,
    },
    {
      key: "metric",
      label: columns[2],
      align: "right",
      sortValue: (row) => row.metric,
      sortType: "number",
      render: (row) => <span className="tabular-nums font-semibold">{row.metric || "—"}</span>,
    },
    {
      key: "status",
      label: columns[3],
      sortValue: (row) => row.status || "active",
      sortType: "status",
      render: (row) => <StatusPill label={(row.status || "active").replace(/_/g, " ")} tone={row.tone || "neutral"} />,
    },
  ];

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
        <DataTable
          columns={tableColumns}
          rows={rows}
          rowKey={(row) => row.id}
          caption={title}
          loading={loading}
          emptyLabel={emptyMessage}
        />
      </Panel>
    </div>
  );
}
