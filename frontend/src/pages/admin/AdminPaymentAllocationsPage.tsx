import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminPaymentAllocationsPage() {
  return (
    <AdminWorkspaceModule
      title="Payment Allocations"
      subtitle="Match verified customer receipts and advance deposits against issued invoices."
      rows={[
        { id: 1, primary: "ALLOC-2026-089", secondary: "Receipt DEP-2026-001 → INV-2026-0408", metric: "GH₵ 250.00", status: "allocated", tone: "success" },
      ]}
      columns={["Allocation", "Receipt / Invoice", "Amount", "Status"]}
    />
  );
}
