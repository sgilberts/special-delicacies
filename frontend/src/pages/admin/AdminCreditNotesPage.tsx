import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminCreditNotesPage() {
  return (
    <AdminWorkspaceModule
      title="Credit Notes"
      subtitle="Issue credit adjustments against commercial invoices."
      rows={[]}
      columns={["Credit Note #", "Invoice", "Amount", "Status"]}
      emptyMessage="No credit notes have been issued."
    />
  );
}
