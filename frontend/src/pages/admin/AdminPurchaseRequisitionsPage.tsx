import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminPurchaseRequisitionsPage() {
  return (
    <AdminWorkspaceModule
      title="Purchase Requisitions"
      subtitle="Kitchen restock requests awaiting procurement approval."
      rows={[
        { id: 1, primary: "PR-2026-109", secondary: "Fresh Tilapia (40 kg) & Yam Tubers", metric: "GH₵ 2,650.00", status: "pending_approval", tone: "warning" },
      ]}
      columns={["Requisition", "Requested Items", "Est. Cost", "Status"]}
    />
  );
}
