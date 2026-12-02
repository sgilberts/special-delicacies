import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminPurchaseOrdersPage() {
  return (
    <AdminWorkspaceModule
      title="Purchase Orders"
      subtitle="Issued supplier orders, expected delivery dates, and goods receipt matching."
      rows={[
        { id: 1, primary: "PO-2026-312", secondary: "Volta Basin Farms Ltd · Dry Store Restock", metric: "GH₵ 2,400.00", status: "dispatched", tone: "info" },
      ]}
      columns={["PO #", "Supplier", "Amount", "Status"]}
    />
  );
}
