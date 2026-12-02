import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminReceivablesPage() {
  return (
    <AdminWorkspaceModule
      title="Receivables"
      subtitle="Corporate, school, and catering balances awaiting settlement."
      rows={[
        { id: 1, primary: "INV-2026-0412", secondary: "Gold Coast Ventures Ltd", metric: "GH₵ 4,800.00", status: "open", tone: "warning" },
        { id: 2, primary: "INV-2026-0408", secondary: "Ridge International Academy", metric: "GH₵ 6,250.00", status: "settled", tone: "success" },
      ]}
      columns={["Invoice", "Customer / Organisation", "Amount", "Status"]}
    />
  );
}
