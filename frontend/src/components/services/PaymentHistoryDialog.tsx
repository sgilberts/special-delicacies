import { useCallback, useEffect, useState } from "react";
import { Link } from "react-router-dom";
import api from "@/lib/api";
import { EmptyState, ErrorBanner, LoadingState, Modal, StatusPill, buttonSecondary } from "@/components/inventory/InventoryUi";
import { formatCedis } from "@/lib/hospitality";
import type { ServicePayment, ServiceRow } from "@/types/services";
import ServiceFinancialCard from "./ServiceFinancialCard";

const TONES: Record<string, "success" | "warning" | "danger" | "neutral"> = {
  succeeded: "success", pending: "warning", failed: "danger", cancelled: "neutral", refunded: "neutral",
};

export default function PaymentHistoryDialog({ row, onClose }: { row: Pick<ServiceRow, "source" | "id" | "reference">; onClose: () => void }) {
  const [data, setData] = useState<{ record: ServiceRow; payments: ServicePayment[] } | null>(null);
  const [failed, setFailed] = useState(false);

  const load = useCallback(async () => {
    setFailed(false);
    try {
      const response = await api.get<{ data: { record: ServiceRow; payments: ServicePayment[] } }>(`/admin/dashboard/services/${row.source}/${row.id}/payments`);
      setData(response.data.data);
    } catch {
      setFailed(true);
    }
  }, [row.source, row.id]);
  useEffect(() => { void load(); }, [load]);

  return (
    <Modal title={`Payments — ${row.reference}`} onClose={onClose} wide>
      {failed ? (
        <div className="space-y-3">
          <ErrorBanner message="The payment history could not be loaded." />
          <button type="button" className={buttonSecondary} onClick={() => void load()}>Try again</button>
        </div>
      ) : !data ? <LoadingState label="Loading payments…" /> : (
        <div className="space-y-4">
          {data.record.financials && <ServiceFinancialCard serviceStatus={data.record.status.replace(/_/g, " ")} financials={data.record.financials} />}
          {data.record.invoice && (
            <Link to={`/admin/commercial-documents?document=${data.record.invoice.id}`} className={`${buttonSecondary} no-underline`}>
              Open invoice {data.record.invoice.number}
            </Link>
          )}
          {data.payments.length === 0 ? <EmptyState message="No payments have been recorded." /> : (
            <ul className="space-y-2">
              {data.payments.map((payment) => (
                <li key={payment.reference} className="rounded-xl border border-[var(--color-border)] p-3 text-sm">
                  <div className="flex flex-wrap items-center justify-between gap-2">
                    <span className="font-bold tabular-nums text-[var(--color-text)]">{formatCedis(payment.amount)}</span>
                    <StatusPill label={payment.status} tone={TONES[payment.status] ?? "neutral"} />
                  </div>
                  <p className="mt-1 text-xs text-[var(--color-text-secondary)]">
                    {payment.purpose} · {payment.method}{payment.at ? ` · ${new Date(payment.at).toLocaleString()}` : ""}
                  </p>
                  <p className="mt-0.5 break-all font-mono text-xs text-[var(--color-text-secondary)]">{payment.reference}</p>
                  {payment.status === "succeeded" && data.record.invoice && payment.applied !== payment.amount && (
                    <p className="mt-1 text-xs font-semibold text-[var(--color-text)]">{formatCedis(payment.applied)} applied to the invoice.</p>
                  )}
                </li>
              ))}
            </ul>
          )}
        </div>
      )}
    </Modal>
  );
}
