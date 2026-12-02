import { useEffect, useState, type FormEvent } from "react";
import { Link } from "react-router-dom";
import { Plus, QrCode } from "lucide-react";
import api from "@/lib/api";
import { PageHeader, Panel, StatusPill, TableShell, Td, Th, buttonPrimary, inputClass } from "@/components/inventory/InventoryUi";

type TableRow = {
  id: number;
  table_number: string;
  capacity: number;
  seating_area_id: number;
  seating_area_name: string;
  status: string;
  qr_token: string;
};

export default function AdminTablesPage() {
  const [tables, setTables] = useState<TableRow[]>([]);
  const [tableNumber, setTableNumber] = useState("");
  const [capacity, setCapacity] = useState("4");

  const load = async () => {
    const res = await api.get<{ data: TableRow[] }>("/admin/tables");
    setTables(res.data.data || []);
  };

  useEffect(() => {
    void load();
  }, []);

  const addTable = async (e: FormEvent) => {
    e.preventDefault();
    await api.post("/admin/tables", { table_number: tableNumber, capacity: Number(capacity) });
    setTableNumber("");
    await load();
  };

  return (
    <div className="space-y-6">
      <PageHeader
        title="Dining Tables"
        subtitle="Floor capacity and active QR tokens across dining zones."
        actions={
          <Link to="/admin/qr-codes" className="btn-accent inline-flex items-center gap-1.5 rounded-xl px-4 py-2 text-sm font-bold no-underline">
            <QrCode className="h-4 w-4" /> View Table QR Codes
          </Link>
        }
      />

      <Panel>
        <form onSubmit={addTable} className="grid gap-3 sm:grid-cols-3">
          <input required value={tableNumber} onChange={(e) => setTableNumber(e.target.value)} placeholder="Table number (e.g. T6)" className={inputClass} />
          <input required type="number" min="1" value={capacity} onChange={(e) => setCapacity(e.target.value)} placeholder="Seats" className={inputClass} />
          <button type="submit" className={buttonPrimary}>
            <Plus className="h-4 w-4" /> Add Table
          </button>
        </form>
      </Panel>

      <Panel>
        <div className="hidden md:block">
          <TableShell>
            <thead>
              <tr>
                <Th>Table</Th>
                <Th>Area</Th>
                <Th>Capacity</Th>
                <Th>Status</Th>
                <Th>QR Landing</Th>
              </tr>
            </thead>
            <tbody className="divide-y divide-[var(--color-border)]">
              {tables.map((t) => (
                <tr key={t.id} className="hover:bg-[var(--color-surface-secondary)]/50">
                  <Td className="font-bold">{t.table_number}</Td>
                  <Td>{t.seating_area_name}</Td>
                  <Td className="tabular-nums">{t.capacity} seats</Td>
                  <Td>
                    <StatusPill label={t.status} tone={t.status === "available" ? "success" : "warning"} />
                  </Td>
                  <Td>
                    <Link to={`/table/${t.qr_token}`} className="font-mono text-xs font-semibold text-[var(--color-accent)] no-underline hover:underline">
                      /table/{t.qr_token}
                    </Link>
                  </Td>
                </tr>
              ))}
            </tbody>
          </TableShell>
        </div>

        <div className="space-y-2.5 md:hidden">
          {tables.map((t) => (
            <div key={t.id} className="rounded-2xl border border-[var(--color-border)] bg-[var(--color-surface-secondary)]/55 p-3.5">
              <div className="flex items-start justify-between gap-2">
                <div>
                  <p className="font-display text-sm font-bold text-[var(--color-text)]">Table {t.table_number}</p>
                  <p className="mt-0.5 text-xs text-[var(--color-text-secondary)]">
                    {t.seating_area_name} · {t.capacity} seats
                  </p>
                </div>
                <StatusPill label={t.status} tone={t.status === "available" ? "success" : "warning"} />
              </div>
              <div className="mt-2.5 border-t border-[var(--color-border)] pt-2">
                <Link to={`/table/${t.qr_token}`} className="font-mono text-xs font-semibold text-[var(--color-accent)] no-underline hover:underline">
                  Open /table/{t.qr_token} →
                </Link>
              </div>
            </div>
          ))}
        </div>
      </Panel>
    </div>
  );
}
