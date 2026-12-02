import { useEffect, useState } from "react";
import { Link } from "react-router-dom";
import { ArrowRight, QrCode } from "lucide-react";
import api from "@/lib/api";
import { getSpiceTileAccent } from "@/lib/hospitality";
import { PageHeader, Panel } from "@/components/inventory/InventoryUi";

type TableRow = {
  id: number;
  table_number: string;
  capacity: number;
  seating_area_name: string;
  qr_token: string;
};

export default function AdminQrCodesPage() {
  const [tables, setTables] = useState<TableRow[]>([]);

  useEffect(() => {
    api.get<{ data: TableRow[] }>("/admin/tables").then((res) => setTables(res.data.data || []));
  }, []);

  return (
    <div className="space-y-6">
      <PageHeader title="Table QR Codes" subtitle="Direct QR dining links guests scan to browse the menu and order from their table." />

      <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        {tables.map((t, index) => {
          const accent = getSpiceTileAccent(index);
          return (
            <Panel key={t.id} className="flex flex-col justify-between gap-4">
              <div className="flex items-start justify-between gap-3">
                <div>
                  <p className="font-display text-lg font-extrabold text-[var(--color-text)]">Table {t.table_number}</p>
                  <p className="mt-0.5 text-xs text-[var(--color-text-secondary)]">
                    {t.seating_area_name} · {t.capacity} guests
                  </p>
                </div>
                <div className={`rounded-2xl border p-3 ${accent.bg} ${accent.text} ${accent.border}`}>
                  <QrCode className="h-7 w-7" />
                </div>
              </div>
              <div className="rounded-xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)] px-3 py-2 font-mono text-xs text-[var(--color-text-secondary)]">
                {t.qr_token}
              </div>
              <Link
                to={`/table/${t.qr_token}`}
                className="btn-accent inline-flex items-center justify-center gap-1.5 rounded-xl px-4 py-2.5 text-center text-xs font-bold no-underline"
              >
                Open Table Ordering View <ArrowRight className="h-3.5 w-3.5" />
              </Link>
            </Panel>
          );
        })}
      </div>
    </div>
  );
}
