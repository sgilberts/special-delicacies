import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminCreditReversalsPage() {
  return (
    <AdminWorkspaceModule
      title="Credit Reversals"
      subtitle="Audit and approve reversals of designated customer credit entries."
      rows={[]}
      columns={["Reversal #", "Account", "Amount", "Status"]}
      emptyMessage="No credit reversals recorded."
    />
  );
}
