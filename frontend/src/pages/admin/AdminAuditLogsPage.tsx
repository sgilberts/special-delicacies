import AdminWorkspaceModule from "./AdminWorkspaceModule";

export default function AdminAuditLogsPage() {
  return (
    <AdminWorkspaceModule
      title="Audit Logs"
      subtitle="Immutable trail of authentication, financial approvals, and operational changes."
      rows={[
        { id: 1, primary: "auth.staff_login", secondary: "super-admin@special-delicacies.local", metric: "Console Session", status: "verified", tone: "success" },
        { id: 2, primary: "menu.price_verified", secondary: "Party Jollof & Grilled Chicken", metric: "GH₵ 95.00", status: "logged", tone: "info" },
        { id: 3, primary: "customer.deposit_credited", secondary: "CUST-0001 · Ama Serwaa", metric: "GH₵ 250.00", status: "verified", tone: "success" },
      ]}
      columns={["Action", "Actor / Subject", "Detail", "State"]}
    />
  );
}
