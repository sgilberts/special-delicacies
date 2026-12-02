import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminCommercialDocumentsPage() {
  return (
    <AdminWorkspaceModule
      title="Quotations & Invoices"
      subtitle="Manage event catering quotations, proforma invoices, and commercial tax receipts."
      rows={[
        { id: 1, primary: "QT-2026-0811", secondary: "Corporate Summit Catering · 80 guests", metric: "GH₵ 11,200.00", status: "issued", tone: "info" },
        { id: 2, primary: "INV-2026-0412", secondary: "Gold Coast Ventures Ltd", metric: "GH₵ 4,800.00", status: "open", tone: "warning" },
      ]}
      columns={["Document #", "Account / Event", "Amount", "Status"]}
    />
  );
}
