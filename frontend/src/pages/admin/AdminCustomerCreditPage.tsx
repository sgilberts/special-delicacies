import StaffDepositPanel from "@/components/admin/StaffDepositPanel";
import { useAuth } from "@/app/providers/useAuth";
import { PageHeader } from "@/components/inventory/InventoryUi";

export default function AdminCustomerCreditPage() {
  const { user } = useAuth();
  const isSuperAdmin = user?.roles?.includes("super-admin") ?? false;
  const canManage = isSuperAdmin || (user?.permissions ?? []).includes("financials.customer_credit.manage");

  return (
    <div className="space-y-6">
      <PageHeader title="Customer Credit & Advances" subtitle="Record offline deposits, verify bank transfers, and designate customer credit balances." />
      <StaffDepositPanel canManage={canManage} />
    </div>
  );
}
