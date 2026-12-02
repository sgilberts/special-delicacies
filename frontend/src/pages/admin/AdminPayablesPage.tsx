import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminPayablesPage() {
  return (
    <AdminWorkspaceModule
      title="Payables"
      subtitle="Approved supplier invoices scheduled for settlement."
      rows={[
        { id: 1, primary: "SUP-INV-118", secondary: "Volta Basin Farms Ltd", metric: "GH₵ 2,400.00", status: "approved", tone: "info" },
        { id: 2, primary: "SUP-INV-114", secondary: "Accra Fresh Seafood Co.", metric: "GH₵ 1,850.00", status: "paid", tone: "success" },
      ]}
      columns={["Bill #", "Supplier", "Amount", "Status"]}
    />
  );
}
