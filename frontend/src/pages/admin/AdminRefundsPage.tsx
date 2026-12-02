import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminRefundsPage() {
  return (
    <AdminWorkspaceModule
      title="Refunds"
      subtitle="Initiate, approve, and reconcile customer payment refunds."
      rows={[]}
      columns={["Refund #", "Order / Receipt", "Amount", "Status"]}
      emptyMessage="No pending or completed refunds in the current period."
    />
  );
}
