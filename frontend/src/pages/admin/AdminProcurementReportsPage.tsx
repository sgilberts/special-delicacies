import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminProcurementReportsPage() {
  return (
    <AdminWorkspaceModule
      title="Procurement Reports"
      subtitle="Supplier spend breakdown, lead-time variance, and order fulfilment performance."
      rows={[
        { id: 1, primary: "Monthly Supplier Spend", secondary: "12 verified purchase orders", metric: "GH₵ 26,400.00", status: "on_budget", tone: "success" },
      ]}
      columns={["Report", "Sample Size", "Total Spend", "Status"]}
    />
  );
}
