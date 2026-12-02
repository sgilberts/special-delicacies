import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminFinancialManagementPage() {
  return (
    <AdminWorkspaceModule
      title="Financial Management"
      subtitle="Unified view of categories, receivables, payables, cost centres, and credit controls."
      stats={[
        { label: "Active Cost Centres", value: 4, tone: "info" },
        { label: "Open Receivables", value: "GH₵ 1,240.00", tone: "warning" },
        { label: "Payables Due", value: "GH₵ 680.00", tone: "neutral" },
      ]}
      rows={[
        { id: 1, primary: "Restaurant Operations", secondary: "Dine-in, Takeaway & Delivery Receipts", metric: "GH₵ 45,200.00", status: "balanced", tone: "success" },
        { id: 2, primary: "Event Catering", secondary: "Deposits & Milestone Invoices", metric: "GH₵ 18,450.00", status: "active", tone: "info" },
        { id: 3, primary: "Corporate & School Meals", secondary: "Monthly Consolidated Billing", metric: "GH₵ 12,900.00", status: "active", tone: "info" },
      ]}
      columns={["Ledger Stream", "Scope", "Period Total", "Status"]}
      actionLink={{ label: "Gateways & Deposits", to: "/admin/financials" }}
    />
  );
}
