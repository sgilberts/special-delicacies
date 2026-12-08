import { useEffect, useState } from "react";
import api from "@/lib/api";
import { useAuth } from "@/app/providers/useAuth";
import { formatCedis } from "@/lib/hospitality";
import PaymentGatewayManagement from "@/components/admin/PaymentGatewayManagement";
import StaffDepositPanel from "@/components/admin/StaffDepositPanel";
import { PageHeader, StatCard } from "@/components/inventory/InventoryUi";

type Snapshot = {
  currency: string;
  verified_receipts: string;
  pending_collections: string;
  customer_credits: string;
  refunds_pending: string;
};

export default function AdminFinancialsPage() {
  const { user } = useAuth();
  const isSuperAdmin = user?.roles?.includes("super-admin") ?? false;
  const canManageDeposits = isSuperAdmin || (user?.permissions ?? []).includes("financials.deposits.manage");
  const [snapshot, setSnapshot] = useState<Snapshot | null>(null);

  useEffect(() => {
    api.get<{ data: Snapshot }>("/admin/financials/snapshot").then((res) => setSnapshot(res.data.data));
  }, []);

  return (
    <div className="space-y-6">
      <PageHeader title="Financials & Gateways" subtitle="Payment collections, deposit verification, and Ghana payment gateway providers." />

      <div className="grid gap-3.5 sm:grid-cols-2 lg:grid-cols-4">
        <StatCard label="Verified Receipts" value={formatCedis(snapshot?.verified_receipts ?? 0)} tone="success" />
        <StatCard label="Pending Collections" value={formatCedis(snapshot?.pending_collections ?? 0)} tone="warning" />
        <StatCard label="Customer Credits" value={formatCedis(snapshot?.customer_credits ?? 0)} tone="info" />
        <StatCard label="Pending Refunds" value={formatCedis(snapshot?.refunds_pending ?? 0)} tone="neutral" />
      </div>

      <PaymentGatewayManagement />
      <StaffDepositPanel canManage={canManageDeposits} />
    </div>
  );
}
